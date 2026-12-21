<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\workflow;

use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Redis\Connection\RedisLink;
use Amp\Redis\RedisClient;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use kuaukutsu\poc\queue\stream\event\AttemptOutcome;
use kuaukutsu\poc\queue\stream\event\CallbackEvent;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\MessageAttemptFinishedEvent;
use kuaukutsu\poc\queue\stream\event\MessageAttemptStartedEvent;
use kuaukutsu\poc\queue\stream\exception\WorkflowException;
use kuaukutsu\poc\queue\stream\interceptor\ExactlyOnceInterceptor;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\poc\queue\stream\internal\workflow\TaskHandler;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowCatch;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowClaim;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowMain;
use kuaukutsu\poc\queue\stream\StreamOptions;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\RecordingSubscriber;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use kuaukutsu\poc\queue\stream\tests\unit\support\YieldingRedisLink;
use kuaukutsu\queue\core\handler\HandlerInterface;
use kuaukutsu\queue\core\interceptor\InterceptorInterface;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use Override;
use ReflectionMethod;
use Revolt\EventLoop;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Data\DataSet;
use Testo\Test;
use Throwable;

use function Amp\async;
use function Amp\delay;

#[Test]
#[Covers(TaskHandler::class)]
final class TaskHandlerTest
{
    #[DataSet([false], 'fresh delivery')]
    #[DataSet([true], 'reclaimed delivery')]
    public function keepsWorkerBinding(bool $reclaimed): void
    {
        $handledBy = [];
        $task = new QueueTask(QueueHandlerStub::class);
        $message = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::low));
        $milliseconds = (int)(microtime(true) * 1000) - 2000;
        $id = $milliseconds . '-0';
        $entries = [[$id, ['uuid', $task->getUuid(), 'target', $task->target]]];
        $workers = [];

        foreach (['first', 'second'] as $worker) {
            $batch = $reclaimed ? ['0-0', $entries] : [['queue:high', $entries]];
            $link = new ScriptedRedisLink([$batch, $message, 1, 1, new CancelledException()]);
            $client = new RedisClient($link);
            $schema = QueueSchemaStub::high;
            $stream = new RedisConsume($client, new StreamOptions($worker, $worker), $schema);
            $subscriber = $this->attemptSubscriber();
            $context = new Context(
                $schema,
                $stream,
                new RedisString($client, $schema),
                new EventDispatcher([$subscriber]),
                $worker,
            );
            $handler = new TaskHandler(
                self::handler(static function () use (&$handledBy, $worker): void {
                    $handledBy[] = $worker;
                }),
                null,
            );
            $claim = new WorkflowClaim($handler, $stream);
            $catch = new WorkflowCatch($stream);

            $before = microtime(true);
            if ($reclaimed) {
                $claim($context, $catch);
            } else {
                (new WorkflowMain($handler, $stream))($context, $claim, $catch);
            }
            $after = microtime(true);
            EventLoop::run();
            $workers[$worker] = [$subscriber, $link, $before, $after];
        }

        Assert::same($handledBy, ['first', 'second']);
        foreach ($workers as $worker => [$subscriber, $link, $before, $after]) {
            $finished = $this->finishedAttempt($subscriber);
            $started = $subscriber->events()[0][1];
            Assert::instanceOf($started, MessageAttemptStartedEvent::class);
            Assert::same([$started->routingKey, $started->groupName], ['high', $worker]);
            Assert::same([$finished->routingKey, $finished->groupName], ['high', $worker]);
            if ($reclaimed) {
                Assert::null($finished->queueWaitSeconds);
            } else {
                $this->assertQueueWait($finished, $milliseconds, $before, $after);
            }

            $calls = $link->calls();
            Assert::same(array_column($calls, 0), $reclaimed
                ? ['XAUTOCLAIM', 'get', 'XACK', 'del']
                : ['XREADGROUP', 'get', 'XACK', 'del', 'XREADGROUP']);
            Assert::same($calls[2], ['XACK', ['queue:high', $worker, $id]]);
            Assert::same($calls[3], ['del', $calls[1][1]]);
        }
    }

    public function overlapsTwoAttempts(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $data = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $subscriber = $this->attemptSubscriber();
        $context = $this->context(new ScriptedRedisLink([$data, $data]), $subscriber);
        $catch = static function (): void {
        };
        $runs = [];
        $gates = [new DeferredFuture(), new DeferredFuture()];

        foreach ($gates as $index => $gate) {
            $entered = new DeferredFuture();
            $handler = new TaskHandler(
                self::handler(static function () use ($entered, $gate): void {
                    $entered->complete();
                    $gate->getFuture()->await();
                }),
                null,
            );
            $runs[] = async($handler->run(...), $context, '1000-' . $index, $payload, $catch, false);
            $entered->getFuture()->await();
        }

        EventLoop::run();
        $whileBothRunning = count($subscriber->events());
        $gates[1]->complete();
        $secondAck = $runs[1]->await();
        EventLoop::run();
        $afterSecondFinished = count($subscriber->events());
        $gates[0]->complete();
        $firstAck = $runs[0]->await();
        EventLoop::run();

        Assert::same([$firstAck, $secondAck], [true, true]);
        Assert::same([$whileBothRunning, $afterSecondFinished], [2, 3]);
        $levels = [0];
        foreach ($subscriber->events() as [$name, $event]) {
            if ($name === Event::MessageAttemptStarted) {
                Assert::instanceOf($event, MessageAttemptStartedEvent::class);
                $change = 1;
            } else {
                Assert::instanceOf($event, MessageAttemptFinishedEvent::class);
                $change = -1;
            }

            Assert::same([$event->routingKey, $event->groupName], ['high', 'workers']);
            $levels[] = $levels[array_key_last($levels)] + $change;
        }

        Assert::same($levels, [0, 1, 2, 1, 0]);
    }

    public function measuresElapsedAttemptTime(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $data = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $subscriber = $this->attemptSubscriber();
        $link = new YieldingRedisLink(new ScriptedRedisLink([$data]), 0.01);
        $context = $this->context($link, $subscriber);
        /** @var DeferredFuture<float> $handlerElapsed */
        $handlerElapsed = new DeferredFuture();
        $handler = new TaskHandler(
            self::handler(static function () use ($handlerElapsed): void {
                $started = hrtime(true);
                delay(0.01);
                $handlerElapsed->complete((hrtime(true) - $started) / 1e9);
            }),
            null,
        );
        $catch = static function (): void {
        };

        $started = hrtime(true);
        async($handler->run(...), $context, '1000-0', $payload, $catch, false)->await();
        $attemptElapsed = (hrtime(true) - $started) / 1e9;
        EventLoop::run();

        // Allow for rounding when hrtime() returns floating-point clock readings.
        $tolerance = 0.000001;
        Assert::true($handlerElapsed->isComplete());
        Assert::float($link->getElapsedSeconds())->greaterThanOrEqual(0.01);
        Assert::float($this->finishedAttempt($subscriber)->durationSeconds)
            ->greaterThanOrEqual(
                $link->getElapsedSeconds() + $handlerElapsed->getFuture()->await() - $tolerance,
            )
            ->lessThanOrEqual($attemptElapsed + $tolerance);
    }

    public function completesDeferredErrorCallback(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $data = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $subscriber = new RecordingSubscriber(Event::CallbackDeferred, Event::CallbackDone);
        $context = $this->context(new ScriptedRedisLink([$data]), $subscriber);
        $failure = new RuntimeException();
        $handler = new TaskHandler(
            self::handler(static function () use ($failure): never {
                throw $failure;
            }),
            null,
        );
        $routed = [];
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $ack = $handler->run($context, '1000-0', $payload, $catch, false);
        EventLoop::run();

        Assert::false($ack);
        Assert::same($routed, [$failure]);
        $events = $subscriber->events();
        Assert::same(array_column($events, 0), [Event::CallbackDeferred, Event::CallbackDone]);
        $deferred = $events[0][1];
        $done = $events[1][1];
        Assert::instanceOf($deferred, CallbackEvent::class);
        Assert::instanceOf($done, CallbackEvent::class);
        Assert::same($done->id, $deferred->id);
    }

    /**
     * @param 'return'|'duplicate'|'swallow'|'throw' $handlerPath
     */
    #[DataProvider('handlerPaths')]
    public function finishesAttemptOnceForHandlerPath(
        string $handlerPath,
        bool $cancellation,
        AttemptOutcome $expectedOutcome,
        bool $expectedAck,
        bool $expectedRouting,
        bool $withCatch,
    ): void {
        $task = new QueueTask(QueueHandlerStub::class);
        $message = QueueMessage::makeMessage(
            $task,
            QueueContext::make(QueueSchemaStub::high)->incrAttempt(3),
        );
        $failure = $cancellation ? new CancelledException() : new RuntimeException();
        $link = new ScriptedRedisLink([$message]);
        $subscriber = $this->attemptSubscriber();
        $context = $this->context($link, $subscriber);
        $caught = [];
        $routed = [];
        $handler = new TaskHandler(
            self::handler(static function (QueueMessage $message) use ($handlerPath, $failure): void {
                match ($handlerPath) {
                    'return' => null,
                    'duplicate' => (new ExactlyOnceInterceptor(
                        new RedisClient(new ScriptedRedisLink([null])),
                    ))->intercept($message, self::handler(static function (): never {
                        throw new RuntimeException();
                    })),
                    'swallow' => self::swallow($failure),
                    'throw' => throw $failure,
                };
            }),
            $withCatch ? static function (?string $storedMessage, Throwable $error) use (&$caught): void {
                $caught[] = [$storedMessage, $error];
            } : null,
        );
        $payload = Payload::fromTask($task);
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $ack = $handler->run($context, '1000-0', $payload, $catch, false);
        EventLoop::run();

        Assert::same($ack, $expectedAck);
        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->outcome, $expectedOutcome);
        Assert::same($routed, $expectedRouting ? [$failure] : []);
        Assert::same($caught, $withCatch ? [[$message, $failure]] : []);
        Assert::same(array_column($link->calls(), 0), ['get']);
        Assert::same($finished->attempt, 3);
    }

    /** @return iterable<string, array{string, bool, AttemptOutcome, bool, bool, bool}> */
    public static function handlerPaths(): iterable
    {
        yield 'normal return' => ['return', false, AttemptOutcome::Returned, true, false, false];
        yield 'duplicate skipped' => ['duplicate', false, AttemptOutcome::Returned, true, false, false];
        yield 'exception swallowed inside the chain' => [
            'swallow', false, AttemptOutcome::Returned, true, false, false,
        ];
        yield 'handler exception' => ['throw', false, AttemptOutcome::Error, false, true, false];
        yield 'handler exception with catch' => ['throw', false, AttemptOutcome::Error, true, false, true];
        yield 'handler cancellation without a timeout' => ['throw', true, AttemptOutcome::Timeout, true, true, false];
    }

    #[DataSet([null], 'missing payload')]
    #[DataSet([''], 'empty payload')]
    public function routesMissingOrEmptyPayloadOnce(?string $response): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $link = new ScriptedRedisLink([$response]);
        $subscriber = $this->attemptSubscriber();
        $context = $this->context($link, $subscriber);
        $routed = [];
        $handler = new TaskHandler(self::handler(static function (): void {
        }), null);
        $payload = Payload::fromTask($task);
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $ack = $handler->run($context, '1000-0', $payload, $catch, false);
        EventLoop::run();

        Assert::true($ack);
        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->outcome, AttemptOutcome::InvalidPayload);
        Assert::same($finished->attempt, null);
        Assert::count($routed, 1);
        Assert::instanceOf($routed[0], WorkflowException::class);
        Assert::same(array_column($link->calls(), 0), ['get']);
    }

    public function handlesNestedPayloadWithAllowedClassAndEnum(): void
    {
        $arguments = ['options' => [
            'scheduledAt' => new DateTimeImmutable('2026-12-21T09:30:00+00:00'),
            'queue' => QueueSchemaStub::low,
        ]];
        $task = new QueueTask(QueueHandlerStub::class, $arguments);
        $message = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $subscriber = $this->attemptSubscriber();
        $context = $this->context(new ScriptedRedisLink([$message]), $subscriber);
        $handled = [];
        $handler = new TaskHandler(
            self::handler(static function (QueueMessage $message) use (&$handled): void {
                $handled[] = $message->task->arguments;
            }),
            null,
            [DateTimeImmutable::class, QueueSchemaStub::class],
        );
        $catch = static function (): void {
        };

        $ack = $handler->run($context, '1000-0', Payload::fromTask($task), $catch, false);
        EventLoop::run();

        Assert::true($ack);
        Assert::same($this->finishedAttempt($subscriber)->outcome, AttemptOutcome::Returned);
        Assert::equals($handled, [$arguments]);
    }

    #[DataSet([new DateTimeImmutable('2026-12-21T09:30:00+00:00')], 'unlisted class')]
    #[DataSet([QueueSchemaStub::low], 'unlisted enum')]
    public function rejectsNestedPayloadClassesByDefault(object $value): void
    {
        $task = new QueueTask(QueueHandlerStub::class, ['options' => ['value' => $value]]);
        $message = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $subscriber = $this->attemptSubscriber();
        $context = $this->context(new ScriptedRedisLink([$message]), $subscriber);
        $handled = false;
        $handler = new TaskHandler(self::handler(static function () use (&$handled): void {
            $handled = true;
        }), null);
        $routed = [];
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $ack = $handler->run($context, '1000-0', Payload::fromTask($task), $catch, false);
        EventLoop::run();

        Assert::true($ack);
        Assert::false($handled);
        Assert::same($this->finishedAttempt($subscriber)->outcome, AttemptOutcome::InvalidPayload);
        Assert::count($routed, 1);
        Assert::instanceOf($routed[0], WorkflowException::class);
    }

    public function wrapsCorruptedPayloadFailureAsPrevious(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $corrupted = extension_loaded('igbinary')
            ? igbinary_serialize([null, null])
            : serialize([null, null]);
        $link = new ScriptedRedisLink([$corrupted]);
        $subscriber = $this->attemptSubscriber();
        $context = $this->context($link, $subscriber);
        $routed = [];
        $handler = new TaskHandler(self::handler(static function (): void {
        }), null);
        $payload = Payload::fromTask($task);
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $ack = $handler->run($context, '1000-0', $payload, $catch, false);
        EventLoop::run();

        Assert::true($ack);
        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->outcome, AttemptOutcome::InvalidPayload);
        Assert::same($finished->attempt, null);
        Assert::count($routed, 1);
        Assert::instanceOf($routed[0], WorkflowException::class);
        Assert::instanceOf($routed[0]->getPrevious(), InvalidArgumentException::class);
        Assert::same(array_column($link->calls(), 0), ['get']);
    }

    public function propagatesPayloadLoadFailureByIdentity(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $failure = new RuntimeException();
        $link = new ScriptedRedisLink([$failure]);
        $subscriber = $this->attemptSubscriber();
        $context = $this->context($link, $subscriber);
        $caught = [];
        $routed = [];
        $handler = new TaskHandler(
            self::handler(static function (): void {
            }),
            static function (?string $message, Throwable $error) use (&$caught): void {
                $caught[] = [$message, $error];
            },
        );
        $payload = Payload::fromTask($task);
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };

        $result = async($handler->run(...), $context, '1000-0', $payload, $catch, false)
            ->catch(static fn(Throwable $error): Throwable => $error)
            ->await();
        EventLoop::run();

        Assert::same($result, $failure);
        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->outcome, AttemptOutcome::Error);
        Assert::same($finished->attempt, null);
        Assert::same($caught, []);
        Assert::same($routed, []);
        Assert::same(array_column($link->calls(), 0), ['get']);
    }

    public function emitsTimedOutAttemptWhileHandlerIsPending(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $message = QueueMessage::makeMessage(
            $task,
            QueueContext::make(QueueSchemaStub::high)->withTimeout(1)->incrAttempt(3),
        );
        $link = new ScriptedRedisLink([$message]);
        $subscriber = $this->attemptSubscriber();
        $context = $this->context($link, $subscriber);
        $routed = [];
        $gate = new DeferredFuture();
        $handlerFinished = new DeferredFuture();
        $handler = new TaskHandler(self::handler(static function () use ($gate, $handlerFinished): void {
            $gate->getFuture()->await();
            $handlerFinished->complete();
        }), null);
        $payload = Payload::fromTask($task);
        $catch = static function (
            Context $context,
            string $id,
            Payload $payload,
            Throwable $error,
        ) use (&$routed): void {
            $routed[] = $error;
        };
        // Amp's timeout is unreferenced; the watchdog keeps the loop alive and bounds the wait.
        $watchdog = EventLoop::delay(5, static fn() => $gate->complete());

        try {
            $ack = async($handler->run(...), $context, '1000-0', $payload, $catch, false)->await();
        } finally {
            EventLoop::cancel($watchdog);
        }

        EventLoop::run();
        $eventsAtReturn = $subscriber->events();
        $finishedAtReturn = $handlerFinished->isComplete();
        $gate->complete();
        EventLoop::run();

        Assert::true($ack);
        Assert::false($finishedAtReturn);
        Assert::true($handlerFinished->isComplete());
        Assert::same($eventsAtReturn, $subscriber->events());
        Assert::count($routed, 1);
        Assert::instanceOf($routed[0], CancelledException::class);
        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->outcome, AttemptOutcome::Timeout);
        Assert::same($finished->attempt, 3);
        Assert::same(array_column($link->calls(), 0), ['get']);
    }

    public function reportsZeroWaitAtTheEntryTimestamp(): void
    {
        $handler = new TaskHandler(self::handler(static function (): void {
        }), null);
        $method = new ReflectionMethod(TaskHandler::class, 'queueWaitSeconds');

        $wait = $method->invoke($handler, '1234-9', 1.234);

        Assert::same($wait, 0.0);
    }

    #[DataSet([-2000, false], 'fresh ID from two seconds ago')]
    #[DataSet([-2000, true], 'reclaimed ID')]
    #[DataSet([null, false], 'invalid ID')]
    #[DataSet([60000, false], 'future ID')]
    public function measurementsAreOptional(?int $offsetMilliseconds, bool $reclaimed): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $data = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high)->incrAttempt(3));
        $subscriber = $this->attemptSubscriber();
        $context = $this->context(new ScriptedRedisLink([$data]), $subscriber);
        $handler = new TaskHandler(self::handler(static function (): void {
        }), null);
        $payload = Payload::fromTask($task);
        $catch = static function (): void {
        };
        $milliseconds = (int)(microtime(true) * 1000) + ($offsetMilliseconds ?? 0);
        $id = $offsetMilliseconds === null ? 'invalid-id' : $milliseconds . '-9';

        $before = microtime(true);
        $handler->run($context, $id, $payload, $catch, $reclaimed);
        $after = microtime(true);
        EventLoop::run();

        $finished = $this->finishedAttempt($subscriber);
        Assert::same($finished->attempt, 3);
        if ($reclaimed || $offsetMilliseconds === null || $offsetMilliseconds > 0) {
            Assert::null($finished->queueWaitSeconds);
        } else {
            $this->assertQueueWait($finished, $milliseconds, $before, $after);
        }
    }

    private function assertQueueWait(
        MessageAttemptFinishedEvent $event,
        int $milliseconds,
        float $before,
        float $after,
    ): void {
        Assert::float($event->queueWaitSeconds)
            ->greaterThanOrEqual($before - $milliseconds / 1000)
            ->lessThanOrEqual($after - $milliseconds / 1000);
    }

    private function attemptSubscriber(): RecordingSubscriber
    {
        return new RecordingSubscriber(Event::MessageAttemptStarted, Event::MessageAttemptFinished);
    }

    private function finishedAttempt(RecordingSubscriber $subscriber): MessageAttemptFinishedEvent
    {
        $events = $subscriber->events();
        $names = array_column($events, 0);
        Assert::same($names, [Event::MessageAttemptStarted, Event::MessageAttemptFinished]);
        $finished = $events[1][1];
        Assert::instanceOf($finished, MessageAttemptFinishedEvent::class);
        Assert::true($finished->durationSeconds >= 0);

        return $finished;
    }

    private function context(RedisLink $link, RecordingSubscriber $subscriber): Context
    {
        $client = new RedisClient($link);
        $schema = QueueSchemaStub::high;
        $options = new StreamOptions('worker', 'workers');

        return new Context(
            $schema,
            new RedisConsume($client, $options, $schema),
            new RedisString($client, $schema),
            new EventDispatcher([$subscriber]),
            $options->groupName,
        );
    }

    private static function swallow(Throwable $failure): void
    {
        try {
            throw $failure;
        } catch (RuntimeException) {
        }
    }

    /**
     * @param Closure(QueueMessage): void $handle
     */
    private static function handler(Closure $handle): HandlerInterface
    {
        return new readonly class ($handle) implements HandlerInterface {
            /**
             * @param Closure(QueueMessage): void $handle
             */
            public function __construct(private Closure $handle)
            {
            }

            #[Override]
            public function withInterceptors(InterceptorInterface|string ...$interceptors): self
            {
                return $this;
            }

            #[Override]
            public function handle(QueueMessage $message): void
            {
                ($this->handle)($message);
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\event;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use Amp\Redis\RedisClient;
use Closure;
use kuaukutsu\poc\queue\stream\event\AttemptOutcome;
use kuaukutsu\poc\queue\stream\event\DlqOutcome;
use kuaukutsu\poc\queue\stream\event\DlqReason;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\EventInterface;
use kuaukutsu\poc\queue\stream\event\EventSubscriberInterface;
use kuaukutsu\poc\queue\stream\event\MessageAckEvent;
use kuaukutsu\poc\queue\stream\event\MessageAttemptFinishedEvent;
use kuaukutsu\poc\queue\stream\event\MessageAttemptStartedEvent;
use kuaukutsu\poc\queue\stream\event\MessageDLQWrittenEvent;
use kuaukutsu\poc\queue\stream\event\MessagesRedeliveredEvent;
use kuaukutsu\poc\queue\stream\event\StreamFailureReason;
use kuaukutsu\poc\queue\stream\event\StreamOperation;
use kuaukutsu\poc\queue\stream\event\StreamOperationFailedEvent;
use kuaukutsu\poc\queue\stream\internal\Context;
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
use kuaukutsu\queue\core\handler\HandlerInterface;
use kuaukutsu\queue\core\interceptor\InterceptorInterface;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use Override;
use Revolt\EventLoop;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;
use Throwable;

use function Amp\async;
use function Amp\delay;

#[Test]
#[CoversNothing]
final class WorkerMetricsTest
{
    /**
     * @param list<EventSubscriberInterface> $subscribers
     * @return array{Context, RedisConsume}
     */
    private function context(
        RedisLink $link,
        array $subscribers,
        ?Cancellation $cancellation = null,
    ): array {
        $client = new RedisClient($link);
        $schema = QueueSchemaStub::high;
        $options = new StreamOptions('worker', 'workers');
        $stream = new RedisConsume($client, $options, $schema);
        $context = new Context(
            $schema,
            $stream,
            new RedisString($client, $schema),
            new EventDispatcher($subscribers),
            $options->groupName,
            $cancellation,
        );

        return [$context, $stream];
    }

    private function handler(?Closure $callback = null): HandlerInterface
    {
        return new readonly class ($callback) implements HandlerInterface {
            public function __construct(private ?Closure $callback)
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
                $this->callback?->__invoke($message);
            }
        };
    }

    public function observesWholeWorkerWithOneSubscriber(): void
    {
        $subscriber = new RecordingSubscriber(
            Event::MessageAttemptStarted,
            Event::MessageAttemptFinished,
            Event::MessagesRedelivered,
            Event::MessageDLQWritten,
            Event::StreamOperationFailed,
        );

        $task = new QueueTask(QueueHandlerStub::class);
        $message = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $freshId = 'fresh-id';
        $freshScript = new ScriptedRedisLink([
            [['queue:high', [[$freshId, ['uuid', $task->getUuid(), 'target', $task->target]]]]],
            $message,
            0,
            1,
            null,
        ]);
        $cancellation = new DeferredCancellation();
        $freshLink = new class ($freshScript, $cancellation) implements RedisLink {
            private int $reads = 0;

            public function __construct(
                private readonly ScriptedRedisLink $script,
                private readonly DeferredCancellation $cancellation,
            ) {
            }

            #[Override]
            public function execute(string $command, array $parameters): RedisResponse
            {
                $response = $this->script->execute($command, $parameters);
                if ($command === 'XREADGROUP' && ++$this->reads === 2) {
                    $this->cancellation->cancel();
                    delay(0);
                }

                return $response;
            }
        };
        [$freshContext, $freshStream] = $this->context(
            $freshLink,
            [$subscriber],
            $cancellation->getCancellation(),
        );
        $handler = new TaskHandler($this->handler(), null);
        $catch = new WorkflowCatch($freshStream);
        (new WorkflowMain($handler, $freshStream))(
            $freshContext,
            new WorkflowClaim($handler, $freshStream),
            $catch,
        );
        EventLoop::run();

        $badId = '101-0';
        $badUuid = 'corrupted-payload';
        $claimLink = new ScriptedRedisLink([
            ['0-0', [[$badId, ['uuid', $badUuid, 'target', QueueHandlerStub::class]]], []],
            'not a serialized queue message',
            1,
            1,
            0,
            '201-0',
        ]);
        [$claimContext, $claimStream] = $this->context($claimLink, [$subscriber]);
        $claimHandler = new TaskHandler($this->handler(), null);
        (new WorkflowClaim($claimHandler, $claimStream))($claimContext, new WorkflowCatch($claimStream));
        EventLoop::run();

        Assert::same(array_column($freshScript->calls(), 0), ['XREADGROUP', 'get', 'XACK', 'del', 'XREADGROUP']);
        Assert::same($freshScript->calls()[2][1], ['queue:high', 'workers', $freshId]);
        Assert::same(array_column($claimLink->calls(), 0), ['XAUTOCLAIM', 'get', 'XACK', 'del', 'COPY', 'XADD']);
        Assert::same($claimLink->calls()[2][1], ['queue:high', 'workers', $badId]);

        $names = array_column($subscriber->events(), 0);
        $counts = [
            count(array_filter($names, static fn(Event $name): bool => $name === Event::MessageAttemptStarted)),
            count(array_filter($names, static fn(Event $name): bool => $name === Event::MessageAttemptFinished)),
            count(array_filter($names, static fn(Event $name): bool => $name === Event::MessagesRedelivered)),
            count(array_filter($names, static fn(Event $name): bool => $name === Event::MessageDLQWritten)),
            count(array_filter($names, static fn(Event $name): bool => $name === Event::StreamOperationFailed)),
        ];
        Assert::same($counts, [2, 2, 1, 1, 1]);

        $failures = $this->eventsOf($subscriber, Event::StreamOperationFailed, StreamOperationFailedEvent::class);
        Assert::same([
            $failures[0]->routingKey,
            $failures[0]->groupName,
            $failures[0]->operation,
            $failures[0]->reason,
            $failures[0]->requested,
            $failures[0]->acknowledged,
        ], ['high', 'workers', StreamOperation::XAck, StreamFailureReason::AckMismatch, 1, 0]);
    }

    public function preservesRedisTrafficAndCatchDecisionsAcrossSubscriberVariants(): void
    {
        $results = [];
        $task = new QueueTask(QueueHandlerStub::class);
        $message = QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high));
        $readFailure = new RuntimeException('end of scripted reads');
        $handlerFailure = new RuntimeException('handler failed');
        $recording = new RecordingSubscriber(...Event::cases());
        $variants = [
            'baseline' => [],
            'recording' => [$recording],
            'throwing' => [$this->throwingSubscriber()],
        ];
        $id = 'not-a-redis-id';
        foreach ($variants as $variant => $subscribers) {
            $link = new ScriptedRedisLink([
                [['queue:high', [[$id, ['uuid', $task->getUuid(), 'target', $task->target]]]]],
                $message,
                1,
                1,
                $readFailure,
            ]);
            [$context, $stream] = $this->context($link, $subscribers);
            $caught = [];
            $handler = new TaskHandler(
                $this->handler(static fn(): never => throw $handlerFailure),
                static function (?string $payload, Throwable $failure) use (&$caught): void {
                    $caught[] = [$payload, $failure];
                },
            );
            $catch = new WorkflowCatch($stream);
            $workflow = async(static function () use ($context, $stream, $handler, $catch): void {
                (new WorkflowMain($handler, $stream))(
                    $context,
                    new WorkflowClaim($handler, $stream),
                    $catch,
                );
            });
            $observed = $workflow->catch(static fn(Throwable $failure): Throwable => $failure)->await();
            Assert::same($observed, $readFailure);
            EventLoop::run();

            $results[$variant] = [$link->calls(), $caught];
        }

        [$baselineCalls, $baselineCaught] = $results['baseline'];
        foreach (['recording', 'throwing'] as $variant) {
            [$calls, $caught] = $results[$variant];
            Assert::same($calls, $baselineCalls);
            Assert::same($caught, $baselineCaught);
        }
        $payloadKey = hash('xxh3', $task->getUuid() . 'high');
        $read = [
            'XREADGROUP',
            ['GROUP', 'workers', 'worker', 'COUNT', 25, 'BLOCK', 5000, 'STREAMS', 'queue:high', '>'],
        ];
        Assert::same($baselineCalls, [
            $read,
            ['get', [$payloadKey]],
            ['XACK', ['queue:high', 'workers', $id]],
            ['del', [$payloadKey]],
            $read,
        ]);
        Assert::same($baselineCaught, [[$message, $handlerFailure]]);

        $acks = $this->eventsOf($recording, Event::MessageAck, MessageAckEvent::class);
        Assert::same(array_column($acks, 'identityList'), [[$id]]);
    }

    /** @param list<array{string, int|float, array<string, string>}> $expected */
    #[DataProvider('metricMappings')]
    public function mapsEventsToBoundedMetricAttributesAndPreservesZero(
        Event $name,
        EventInterface $event,
        array $expected,
    ): void {
        $routingKeys = ['high', 'low'];
        $groups = ['workers', 'critical'];
        $samples = [];
        $subscriber = $this->exampleSubscriber(
            static function (string $name, int|float $value, array $attributes) use (&$samples): void {
                $samples[] = [$name, $value, $attributes];
            },
            $routingKeys,
            $groups,
        );
        $dispatcher = new EventDispatcher([$subscriber]);

        $dispatcher->trigger($name, $event);

        Assert::same($samples, $expected);
    }

    /**
     * @return iterable<string, array{
     *     Event,
     *     EventInterface,
     *     list<array{string, int|float, array<string, string>}>
     * }>
     */
    public static function metricMappings(): iterable
    {
        $both = ['routing_key' => 'high', 'group' => 'workers'];

        yield 'attempt started with allowed routing key and group' => [
            Event::MessageAttemptStarted,
            new MessageAttemptStartedEvent('high', 'workers'),
            [['queue.attempts.in_flight', 1, $both]],
        ];
        yield 'attempt finished preserves float zero and integer zero' => [
            Event::MessageAttemptFinished,
            new MessageAttemptFinishedEvent('high', 'workers', AttemptOutcome::Returned, 0.125, 0.0, 0),
            [
                ['queue.attempts.in_flight', -1, $both],
                ['queue.attempts', 1, $both + ['outcome' => 'returned']],
                ['queue.attempt.duration', 0.125, $both + ['outcome' => 'returned']],
                ['queue.wait', 0.0, $both],
                ['queue.attempt.number', 0, $both + ['outcome' => 'returned']],
            ],
        ];
        yield 'attempt finished omits null measurements and unknown routing key' => [
            Event::MessageAttemptFinished,
            new MessageAttemptFinishedEvent('unknown', 'workers', AttemptOutcome::Timeout, 0.25, null, null),
            [
                ['queue.attempts.in_flight', -1, ['group' => 'workers']],
                ['queue.attempts', 1, ['group' => 'workers', 'outcome' => 'timeout']],
                ['queue.attempt.duration', 0.25, ['group' => 'workers', 'outcome' => 'timeout']],
            ],
        ];
        yield 'redeliveries map count and allowed attributes' => [
            Event::MessagesRedelivered,
            new MessagesRedeliveredEvent('high', 'workers', 3),
            [['queue.redeliveries', 3, $both]],
        ];
        yield 'dead letter write maps bounded outcome and reason' => [
            Event::MessageDLQWritten,
            new MessageDLQWrittenEvent('high', 'workers', DlqOutcome::Written, DlqReason::InvalidPayload),
            [[
                'queue.dlq.writes',
                1,
                $both + ['outcome' => 'written', 'reason' => 'invalid_payload'],
            ]],
        ];
        yield 'operation failure maps bounded operation and reason' => [
            Event::StreamOperationFailed,
            new StreamOperationFailedEvent(
                'high',
                'workers',
                StreamOperation::XAck,
                StreamFailureReason::AckMismatch,
                2,
                1,
            ),
            [[
                'queue.operation.failures',
                1,
                $both + ['operation' => 'XACK', 'reason' => 'ack_mismatch'],
            ]],
        ];
        yield 'unknown routing key and group are both filtered' => [
            Event::MessageAttemptStarted,
            new MessageAttemptStartedEvent('tenant-123', 'group-456'),
            [['queue.attempts.in_flight', 1, []]],
        ];
        yield 'allowed routing key is retained without an unknown group' => [
            Event::MessageAttemptStarted,
            new MessageAttemptStartedEvent('low', 'group-456'),
            [['queue.attempts.in_flight', 1, ['routing_key' => 'low']]],
        ];
        yield 'allowed group is retained without an unknown routing key' => [
            Event::MessageAttemptStarted,
            new MessageAttemptStartedEvent('tenant-123', 'critical'),
            [['queue.attempts.in_flight', 1, ['group' => 'critical']]],
        ];
    }

    /**
     * @template T of EventInterface
     * @param class-string<T> $class
     * @return list<T>
     */
    private function eventsOf(RecordingSubscriber $subscriber, Event $name, string $class): array
    {
        $events = [];
        foreach ($subscriber->events() as [$eventName, $event]) {
            if ($eventName !== $name) {
                continue;
            }

            Assert::instanceOf($event, $class);
            $events[] = $event;
        }

        return $events;
    }

    private function throwingSubscriber(): EventSubscriberInterface
    {
        return new readonly class implements EventSubscriberInterface {
            /**
             * @return array<string, Closure>
             */
            #[Override]
            public function subscriptions(): array
            {
                $subscriptions = [];
                foreach (Event::cases() as $event) {
                    $subscriptions[$event->name] = static function (): never {
                        throw new RuntimeException('subscriber failed');
                    };
                }

                return $subscriptions;
            }
        };
    }

    /**
     * @param Closure(string, int|float, array<string, string>): void $record
     * @param list<string> $routingKeys
     * @param list<string> $groups
     */
    private function exampleSubscriber(Closure $record, array $routingKeys, array $groups): EventSubscriberInterface
    {
        return new readonly class ($record, $routingKeys, $groups) implements EventSubscriberInterface {
            /**
             * @param Closure(string, int|float, array<string, string>): void $record
             * @param list<string> $routingKeys
             * @param list<string> $groups
             */
            public function __construct(
                private Closure $record,
                private array $routingKeys,
                private array $groups,
            ) {
            }

            #[Override]
            public function subscriptions(): array
            {
                return [
                    Event::MessageAttemptStarted->name => $this->observe(...),
                    Event::MessageAttemptFinished->name => $this->observe(...),
                    Event::MessagesRedelivered->name => $this->observe(...),
                    Event::MessageDLQWritten->name => $this->observe(...),
                    Event::StreamOperationFailed->name => $this->observe(...),
                ];
            }

            private function observe(Event $name, EventInterface $event): void
            {
                if (
                    !$event instanceof MessageAttemptStartedEvent
                    && !$event instanceof MessageAttemptFinishedEvent
                    && !$event instanceof MessagesRedeliveredEvent
                    && !$event instanceof MessageDLQWrittenEvent
                    && !$event instanceof StreamOperationFailedEvent
                ) {
                    return;
                }

                $base = [];
                if (in_array($event->routingKey, $this->routingKeys, true)) {
                    $base['routing_key'] = $event->routingKey;
                }
                if (in_array($event->groupName, $this->groups, true)) {
                    $base['group'] = $event->groupName;
                }

                $outcome = $event instanceof MessageAttemptFinishedEvent ? ['outcome' => $event->outcome->value] : [];
                $samples = match (true) {
                    $event instanceof MessageAttemptStartedEvent => [
                        ['queue.attempts.in_flight', 1, $base],
                    ],
                    $event instanceof MessageAttemptFinishedEvent => [
                        ['queue.attempts.in_flight', -1, $base],
                        ['queue.attempts', 1, $base + $outcome],
                        ['queue.attempt.duration', $event->durationSeconds, $base + $outcome],
                        ['queue.wait', $event->queueWaitSeconds, $base],
                        ['queue.attempt.number', $event->attempt, $base + $outcome],
                    ],
                    $event instanceof MessagesRedeliveredEvent => [
                        ['queue.redeliveries', $event->count, $base],
                    ],
                    $event instanceof MessageDLQWrittenEvent => [
                        ['queue.dlq.writes', 1, $base + [
                            'outcome' => $event->outcome->value,
                            'reason' => $event->reason->value,
                        ]],
                    ],
                    $event instanceof StreamOperationFailedEvent => [
                        ['queue.operation.failures', 1, $base + [
                            'operation' => $event->operation->value,
                            'reason' => $event->reason->value,
                        ]],
                    ],
                };

                foreach ($samples as [$metric, $value, $attributes]) {
                    if ($value !== null) {
                        ($this->record)($metric, $value, $attributes);
                    }
                }
            }
        };
    }
}

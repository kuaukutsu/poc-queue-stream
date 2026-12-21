<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\EventInterface;
use kuaukutsu\poc\queue\stream\event\MessageAckEvent;
use kuaukutsu\poc\queue\stream\event\MessageAttemptFinishedEvent;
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
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\awaitAll;

#[Test]
final class StreamFailureTest
{
    private const array ACK_IDS = ['101-0', '101-0', '102-0'];
    private const string FAILURE_EVENT = 'StreamOperationFailed';

    /** @param 'XREADGROUP'|'XAUTOCLAIM' $operation */
    #[Covers(WorkflowMain::class)]
    #[Covers(WorkflowClaim::class)]
    #[Covers(Context::class)]
    #[DataSet(['XREADGROUP'], 'fresh read disconnects')]
    #[DataSet(['XAUTOCLAIM'], 'reclaim disconnects')]
    public function reportsReadExceptionOnce(string $operation): never
    {
        $failure = new RuntimeException('Connection lost');
        $link = new ScriptedRedisLink([$failure]);
        $subscriber = new RecordingSubscriber(...Event::cases());
        [$context, $stream] = $this->createContext($link, $subscriber);

        $read = async($this->runReadWorkflow(...), $operation, $context, $stream);
        awaitAll([$read]);
        EventLoop::run();

        Assert::same(array_column($link->calls(), 0), [$operation]);
        $this->assertFailure($this->eventsNamed($subscriber, self::FAILURE_EVENT), $operation, 'exception', null, null);

        Expect::exception($failure, same: true);
        $read->await();
        Assert::fail('The workflow returned after a Redis read exception.');
    }

    #[Covers(Context::class)]
    public function reportsAckExceptionOnceAndRetainsBatchForRetry(): never
    {
        $failure = new RuntimeException('Connection lost');
        $link = new ScriptedRedisLink([$failure, 2, 2]);
        $subscriber = new RecordingSubscriber(...Event::cases());
        [$context] = $this->createContext($link, $subscriber);
        $this->queueAckBatch($context);

        $firstAck = async($context->sendAck(...));
        awaitAll([$firstAck]);
        EventLoop::run();

        $ackCall = ['XACK', ['queue:high', 'workers', ...self::ACK_IDS]];
        Assert::same($link->calls(), [$ackCall]);
        Assert::same($this->eventsNamed($subscriber, Event::MessageAck->name), []);
        $failures = $this->eventsNamed($subscriber, self::FAILURE_EVENT);

        $context->sendAck();
        EventLoop::run();

        Assert::same($link->calls(), [$ackCall, $ackCall, $this->deleteCall()]);
        $this->assertAckEvent($subscriber);
        Assert::same($this->eventsNamed($subscriber, self::FAILURE_EVENT), $failures);
        $this->assertFailure($failures, 'XACK', 'exception', 2, null);

        Expect::exception($failure, same: true);
        $firstAck->await();
        Assert::fail('The ACK flush returned after an XACK exception.');
    }

    #[Covers(Context::class)]
    #[Covers(RedisConsume::class)]
    #[DataSet([0, true], 'no unique IDs acknowledged')]
    #[DataSet([1, true], 'some unique IDs acknowledged')]
    #[DataSet([2, false], 'all unique IDs acknowledged')]
    #[DataSet([3, false], 'reply above the unique ID count')]
    public function comparesUniqueAckIds(int $reply, bool $mismatch): void
    {
        $link = new ScriptedRedisLink([$reply, 2]);
        $subscriber = new RecordingSubscriber(...Event::cases());
        [$context] = $this->createContext($link, $subscriber);
        $this->queueAckBatch($context);

        $context->sendAck();
        EventLoop::run();

        Assert::same($link->calls(), [['XACK', ['queue:high', 'workers', ...self::ACK_IDS]], $this->deleteCall()]);
        $this->assertAckEvent($subscriber);
        $failures = $this->eventsNamed($subscriber, self::FAILURE_EVENT);
        if ($mismatch) {
            $this->assertFailure($failures, 'XACK', 'ack_mismatch', 2, $reply);
        } else {
            Assert::same($failures, []);
        }
    }

    #[Covers(WorkflowMain::class)]
    #[Covers(Context::class)]
    public function ignoresSuccessfulEmptyAndCancelledReads(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $queue = QueueContext::make(QueueSchemaStub::high);
        $entry = ['101-0', ['uuid', $task->getUuid(), 'target', $task->target]];
        $script = new ScriptedRedisLink([
            null,
            [['queue:high', [$entry]]],
            QueueMessage::makeMessage($task, $queue),
            1,
            1,
            null,
        ]);
        $cancellation = new DeferredCancellation();
        $link = new class ($script, $cancellation) implements RedisLink {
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
                if ($command === 'XREADGROUP' && ++$this->reads === 3) {
                    $this->cancellation->cancel();
                    // Let the worker stop waiting while the read is still in flight.
                    delay(0);
                }

                return $response;
            }
        };
        $subscriber = new RecordingSubscriber(...Event::cases());
        [$context, $stream] = $this->createContext($link, $subscriber, $cancellation->getCancellation());

        $this->runReadWorkflow('XREADGROUP', $context, $stream);
        EventLoop::run();

        Assert::same(
            array_column($script->calls(), 0),
            ['XREADGROUP', 'XREADGROUP', 'get', 'XACK', 'del', 'XREADGROUP'],
        );
        Assert::count($this->eventsNamed($subscriber, Event::TimeoutCancellation->name), 1);
        Assert::same($this->eventsNamed($subscriber, self::FAILURE_EVENT), []);

        $attempts = $this->eventsNamed($subscriber, Event::MessageAttemptFinished->name);
        Assert::count($attempts, 1);
        [[, $attempt]] = $attempts;
        Assert::instanceOf($attempt, MessageAttemptFinishedEvent::class);
        Assert::true($attempt->queueWaitSeconds !== null);
    }

    #[Covers(WorkflowClaim::class)]
    #[Covers(Context::class)]
    public function ignoresEmptyClaimResponse(): void
    {
        $link = new ScriptedRedisLink([['0-0', []]]);
        $subscriber = new RecordingSubscriber(...Event::cases());
        [$context, $stream] = $this->createContext($link, $subscriber);

        $this->runReadWorkflow('XAUTOCLAIM', $context, $stream);
        EventLoop::run();

        Assert::same(array_column($link->calls(), 0), ['XAUTOCLAIM']);
        Assert::same($this->eventsNamed($subscriber, self::FAILURE_EVENT), []);
    }

    /** @return array{Context, RedisConsume} */
    private function createContext(
        RedisLink $link,
        RecordingSubscriber $subscriber,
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
            new EventDispatcher([$subscriber]),
            $options->groupName,
            $cancellation,
        );

        return [$context, $stream];
    }

    /** @param 'XREADGROUP'|'XAUTOCLAIM' $operation */
    private function runReadWorkflow(string $operation, Context $context, RedisConsume $stream): void
    {
        $handler = new class implements HandlerInterface {
            #[Override]
            public function withInterceptors(InterceptorInterface|string ...$interceptors): self
            {
                return $this;
            }

            #[Override]
            public function handle(QueueMessage $message): void
            {
            }
        };
        $action = new TaskHandler($handler, null);
        $claim = new WorkflowClaim($action, $stream);
        $catch = new WorkflowCatch($stream);

        if ($operation === 'XREADGROUP') {
            (new WorkflowMain($action, $stream))($context, $claim, $catch);

            return;
        }

        $claim($context, $catch);
    }

    private function queueAckBatch(Context $context): void
    {
        $context->setAck(self::ACK_IDS[0], 'payload-a');
        $context->setAck(self::ACK_IDS[1], 'payload-a');
        $context->setAck(self::ACK_IDS[2], 'payload-b');
    }

    /** @return array{'del', list<string>} */
    private function deleteCall(): array
    {
        $first = hash('xxh3', 'payload-ahigh');
        $second = hash('xxh3', 'payload-bhigh');

        return ['del', [$first, $first, $second]];
    }

    private function assertAckEvent(RecordingSubscriber $subscriber): void
    {
        $events = $this->eventsNamed($subscriber, Event::MessageAck->name);
        Assert::count($events, 1);
        [[, $event]] = $events;
        Assert::instanceOf($event, MessageAckEvent::class);
        Assert::same($event->identityList, self::ACK_IDS);
    }

    /** @param list<array{Event, EventInterface}> $events */
    private function assertFailure(
        array $events,
        string $operation,
        string $reason,
        ?int $requested,
        ?int $acknowledged,
    ): void {
        Assert::count($events, 1);
        [[$name, $event]] = $events;
        Assert::same($name, Event::StreamOperationFailed);
        Assert::instanceOf($event, StreamOperationFailedEvent::class);
        Assert::same([$event->routingKey, $event->groupName], ['high', 'workers']);
        Assert::same([$event->operation->value, $event->reason->value], [$operation, $reason]);
        Assert::same([$event->requested, $event->acknowledged], [$requested, $acknowledged]);
    }

    /** @return list<array{Event, EventInterface}> */
    private function eventsNamed(RecordingSubscriber $subscriber, string $name): array
    {
        return array_values(array_filter(
            $subscriber->events(),
            static fn(array $record): bool => $record[0]->name === $name,
        ));
    }
}

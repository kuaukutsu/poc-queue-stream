<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\workflow;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use Amp\Redis\RedisClient;
use DateTimeImmutable;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\EventInterface;
use kuaukutsu\poc\queue\stream\event\MessageDLQWrittenEvent;
use kuaukutsu\poc\queue\stream\event\MessageErrorEvent;
use kuaukutsu\poc\queue\stream\event\SystemExceptionEvent;
use kuaukutsu\poc\queue\stream\exception\WorkflowException;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowCatch;
use kuaukutsu\poc\queue\stream\StreamOptions;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\RecordingSubscriber;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use Override;
use Revolt\EventLoop;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;
use Throwable;

use function Amp\delay;

#[Test]
#[Covers(WorkflowCatch::class)]
final class WorkflowCatchTest
{
    private const string IDENTITY = '101-0';

    public function writesInvalidPayloadToDeadLetterQueue(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $failure = new WorkflowException('Bad payload');
        $link = new ScriptedRedisLink([0, '201-0']);

        $subscriber = $this->handleFailure($link, $payload, $failure);

        $this->assertMessageError($subscriber, Event::MessageCorruptedError, $payload, $failure, 1);
        Assert::same(array_column($link->calls(), 0), ['COPY', 'XADD']);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->reason->value, 'invalid_payload');
        Assert::same($events[0]->outcome->value, 'written');
        $this->assertSafeWriteEvent($events[0], $payload, $failure->getMessage());
    }

    public function writesTimeoutToDeadLetterQueue(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $failure = new CancelledException();
        $link = new ScriptedRedisLink([0, '201-0']);

        $subscriber = $this->handleFailure($link, $payload, $failure);

        $this->assertMessageError($subscriber, Event::MessageTimeoutCancellation, $payload, $failure, 1);
        Assert::same(array_column($link->calls(), 0), ['COPY', 'XADD']);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->reason->value, 'timeout');
        Assert::same($events[0]->outcome->value, 'written');
        $this->assertSafeWriteEvent($events[0], $payload, $failure->getMessage());
    }

    public function writesExhaustedAttemptsToDeadLetterQueue(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $failure = new RuntimeException('Handler failed for this task');
        $link = new ScriptedRedisLink([[[self::IDENTITY, 'worker', 50, 3]], 1, 1, '201-0', 1, 1]);

        $subscriber = $this->handleFailure($link, $payload, $failure);

        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 3);
        $calls = $link->calls();
        Assert::same(array_column($calls, 0), ['XPENDING', 'COPY', 'expire', 'XADD', 'XACK', 'del']);
        Assert::same($calls[4][1], ['queue:high', 'workers', self::IDENTITY]);
        Assert::same($calls[5][1], [$calls[1][1][0]]);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->reason->value, 'attempts_exhausted');
        Assert::same($events[0]->outcome->value, 'written');
        $this->assertSafeWriteEvent($events[0], $payload, $failure->getMessage());
    }

    public function writesHandlerErrorToDeadLetterQueueWhenRetriesAreDisabled(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $failure = new RuntimeException('Handler failed for this task');
        $link = new ScriptedRedisLink([0, '201-0']);

        $subscriber = $this->handleFailure($link, $payload, $failure, maxExceededAttempts: 0);

        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 1);
        Assert::same(array_column($link->calls(), 0), ['COPY', 'XADD']);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->reason->value, 'handler_error');
        Assert::same($events[0]->outcome->value, 'written');
        $this->assertSafeWriteEvent($events[0], $payload, $failure->getMessage());
    }

    #[DataSet([2, 2, 3], 'one delivery before the retry limit')]
    #[DataSet([0, 1, 2], 'zero pending deliveries count as the first attempt')]
    public function retriesBelowAttemptLimit(int $deliveryCount, int $currentAttempt, int $nextAttempt): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $queue = QueueContext::make(QueueSchemaStub::high);
        $failure = new RuntimeException();
        $link = new ScriptedRedisLink([
            [[self::IDENTITY, 'worker', 50, $deliveryCount]],
            QueueMessage::makeMessage($task, $queue),
            'OK',
        ]);

        $subscriber = $this->handleFailure($link, $payload, $failure);

        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, $currentAttempt);
        $this->assertRetryPersisted($link, $payload, $nextAttempt);
        Assert::same($this->writeEvents($subscriber), []);
    }

    public function preservesNestedAllowedPayloadValuesWhenRetrying(): void
    {
        $arguments = ['options' => [
            'scheduledAt' => new DateTimeImmutable('2026-12-21T09:30:00+00:00'),
            'queue' => QueueSchemaStub::low,
        ]];
        $task = new QueueTask(QueueHandlerStub::class, $arguments);
        $payload = Payload::fromTask($task);
        $allowedClasses = [DateTimeImmutable::class, QueueSchemaStub::class];
        $link = new ScriptedRedisLink([
            [[self::IDENTITY, 'worker', 50, 1]],
            QueueMessage::makeMessage($task, QueueContext::make(QueueSchemaStub::high)),
            'OK',
        ]);

        $subscriber = $this->handleFailure(
            $link,
            $payload,
            new RuntimeException(),
            allowedPayloadClasses: $allowedClasses,
        );

        $retry = $this->assertRetryPersisted($link, $payload, 2, $allowedClasses);
        Assert::same($retry->task->getUuid(), $task->getUuid());
        Assert::equals($retry->task->arguments, $arguments);
        Assert::same($this->eventsNamed($subscriber, Event::RuntimeException), []);
        Assert::same($this->writeEvents($subscriber), []);
    }

    public function retriesFromFirstAttemptWhenPendingAwaitIsCancelled(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $queue = QueueContext::make(QueueSchemaStub::high);
        $failure = new RuntimeException();
        $cancelReason = new RuntimeException('Pending lookup timed out');
        $cancellation = new DeferredCancellation();
        $script = new ScriptedRedisLink([
            [[self::IDENTITY, 'worker', 50, 3]],
            QueueMessage::makeMessage($task, $queue),
            'OK',
        ]);
        $link = new readonly class ($script, $cancellation, $cancelReason) implements RedisLink {
            public function __construct(
                private ScriptedRedisLink $script,
                private DeferredCancellation $cancellation,
                private RuntimeException $cancelReason,
            ) {
            }

            #[Override]
            public function execute(string $command, array $parameters): RedisResponse
            {
                $response = $this->script->execute($command, $parameters);
                if ($command === 'XPENDING') {
                    $this->cancellation->cancel($this->cancelReason);
                    // Deliver the cancellation before the pending lookup can return its reply.
                    delay(0);
                }

                return $response;
            }
        };

        $subscriber = $this->handleFailure($link, $payload, $failure, cancellation: $cancellation->getCancellation());

        $timeouts = $this->eventsNamed($subscriber, Event::TimeoutCancellation);
        Assert::count($timeouts, 1);
        Assert::instanceOf($timeouts[0], SystemExceptionEvent::class);
        Assert::instanceOf($timeouts[0]->exception, CancelledException::class);
        Assert::same($timeouts[0]->exception->getPrevious(), $cancelReason);
        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 1);
        $this->assertRetryPersisted($script, $payload, 2);
        Assert::same($this->writeEvents($subscriber), []);
    }

    #[DataSet(['12345678-1234-7123-a000-012345678901', '0000000d-1234-7123-a000-012345678901'], 'standard UUID')]
    #[DataSet(['0', '0000000d0'], 'legacy zero UUID')]
    public function copiesPayloadForDeadLetterEntry(string $uuid, string $copiedUuid): void
    {
        $payload = Payload::fromPayload(['uuid', $uuid, 'target', QueueHandlerStub::class]);
        $reason = 'Handler failed for this task';
        $link = new ScriptedRedisLink([1, 1, '201-0']);

        $this->handleFailure($link, $payload, new RuntimeException($reason), maxExceededAttempts: 0);

        $calls = $link->calls();
        $destination = $this->payloadKey($copiedUuid);
        Assert::same(array_column($calls, 0), ['COPY', 'expire', 'XADD']);
        Assert::same($calls[0][1], [$this->payloadKey($uuid), $destination]);
        Assert::same($calls[1][1], [$destination, 1800]);
        $this->assertDlqEntry($calls[2][1], $reason, $copiedUuid, $payload->target);
    }

    public function recordsSuccessfulDeadLetterWrite(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $handlerFailureMessage = 'Handler failed for this task';
        $failure = new RuntimeException($handlerFailureMessage);
        $link = new ScriptedRedisLink([0, '201-0']);

        $subscriber = $this->handleFailure($link, $payload, $failure, maxExceededAttempts: 0);

        $calls = $link->calls();
        Assert::same(array_column($calls, 0), ['COPY', 'XADD']);
        $this->assertDlqEntry($calls[1][1], $handlerFailureMessage, $payload->uuid, $payload->target);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->outcome->value, 'written');
        $this->assertSafeWriteEvent($events[0], $payload, $handlerFailureMessage);
        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 1);
        Assert::same($this->eventsNamed($subscriber, Event::RuntimeException), []);
    }

    public function recordsMissingDeadLetterIdentityAsError(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $handlerFailureMessage = 'Handler failed for this task';
        $failure = new RuntimeException($handlerFailureMessage);
        $link = new ScriptedRedisLink([1, 1, null]);

        $subscriber = $this->handleFailure($link, $payload, $failure, maxExceededAttempts: 0);

        Assert::same(array_column($link->calls(), 0), ['COPY', 'expire', 'XADD']);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->outcome->value, 'error');
        $this->assertSafeWriteEvent($events[0], $payload, $handlerFailureMessage);
        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 1);
        Assert::same($this->eventsNamed($subscriber, Event::RuntimeException), []);
    }

    public function recordsDeadLetterWriteExceptionAsError(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $handlerFailureMessage = 'Handler failed for this task';
        $writeFailureMessage = 'XADD rejected';
        $failure = new RuntimeException($handlerFailureMessage);
        $writeFailure = new RuntimeException($writeFailureMessage);
        $link = new ScriptedRedisLink([1, 1, $writeFailure]);

        $subscriber = $this->handleFailure($link, $payload, $failure, maxExceededAttempts: 0);

        Assert::same(array_column($link->calls(), 0), ['COPY', 'expire', 'XADD']);
        $this->assertRuntimeException($subscriber, $writeFailure);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->outcome->value, 'error');
        $this->assertSafeWriteEvent($events[0], $payload, $handlerFailureMessage, $writeFailureMessage);
        $this->assertMessageError($subscriber, Event::MessageHandleError, $payload, $failure, 1);
    }

    public function recordsOneErrorWhenPayloadCopyThrows(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $copyFailure = new RuntimeException('COPY rejected');
        $link = new ScriptedRedisLink([$copyFailure]);

        $subscriber = $this->handleFailure($link, $payload, new RuntimeException(), maxExceededAttempts: 0);

        Assert::same(array_column($link->calls(), 0), ['COPY']);
        $this->assertRuntimeException($subscriber, $copyFailure);
        $events = $this->writeEvents($subscriber);
        Assert::count($events, 1);
        Assert::same($events[0]->outcome->value, 'error');
    }

    /**
     * @param non-negative-int $maxExceededAttempts
     * @param list<class-string> $allowedPayloadClasses
     */
    private function handleFailure(
        RedisLink $link,
        Payload $payload,
        Throwable $failure,
        int $maxExceededAttempts = 3,
        ?Cancellation $cancellation = null,
        array $allowedPayloadClasses = [],
    ): RecordingSubscriber {
        $subscriber = new RecordingSubscriber(...Event::cases());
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
        $workflow = new WorkflowCatch($stream, $maxExceededAttempts, $allowedPayloadClasses);

        $workflow($context, self::IDENTITY, $payload, $failure);
        EventLoop::run();

        return $subscriber;
    }

    /**
     * @param list<class-string> $allowedPayloadClasses
     */
    private function assertRetryPersisted(
        ScriptedRedisLink $link,
        Payload $payload,
        int $nextAttempt,
        array $allowedPayloadClasses = [],
    ): QueueMessage {
        $calls = $link->calls();
        $key = $this->payloadKey($payload->uuid);
        Assert::same(array_column($calls, 0), ['XPENDING', 'get', 'set']);
        Assert::same($calls[0][1], ['queue:high', 'workers', self::IDENTITY, self::IDENTITY, 1]);
        Assert::same($calls[1][1], [$key]);
        Assert::same($calls[2][1][0], $key);
        $serialized = $calls[2][1][1];
        Assert::string($serialized);
        $message = QueueMessage::makeFromMessage($serialized, $allowedPayloadClasses);
        Assert::same($message->context->attempt, $nextAttempt);

        return $message;
    }

    /**
     * @param array<int|float|string> $arguments
     */
    private function assertDlqEntry(array $arguments, string $reason, string $uuid, string $target): void
    {
        Assert::count($arguments, 10);
        Assert::same(array_slice($arguments, 0, 2), ['queue:high:dlq', '*']);
        $fields = array_column(array_chunk(array_slice($arguments, 2), 2), 1, 0);
        ksort($fields);
        Assert::same($fields, ['id' => self::IDENTITY, 'reason' => $reason, 'target' => $target, 'uuid' => $uuid]);
    }

    private function payloadKey(string $uuid): string
    {
        return hash('xxh3', $uuid . QueueSchemaStub::high->getRoutingKey());
    }

    /**
     * @return list<EventInterface>
     */
    private function eventsNamed(RecordingSubscriber $subscriber, Event $name): array
    {
        return array_column(array_filter(
            $subscriber->events(),
            static fn(array $record): bool => $record[0] === $name,
        ), 1);
    }

    private function assertMessageError(
        RecordingSubscriber $subscriber,
        Event $name,
        Payload $payload,
        Throwable $exception,
        int $attempt,
    ): void {
        $events = $this->eventsNamed($subscriber, $name);
        Assert::count($events, 1);
        Assert::instanceOf($events[0], MessageErrorEvent::class);
        Assert::same($events[0]->payload, $payload);
        Assert::same($events[0]->exception, $exception);
        Assert::same($events[0]->attempt, $attempt);
    }

    /**
     * @return list<MessageDLQWrittenEvent>
     */
    private function writeEvents(RecordingSubscriber $subscriber): array
    {
        $events = [];
        foreach ($subscriber->events() as [$name, $event]) {
            if ($name->name === 'MessageDLQWritten') {
                Assert::instanceOf($event, MessageDLQWrittenEvent::class);
                $events[] = $event;
            }
        }

        return $events;
    }

    private function assertRuntimeException(RecordingSubscriber $subscriber, RuntimeException $exception): void
    {
        $events = $this->eventsNamed($subscriber, Event::RuntimeException);
        Assert::count($events, 1);
        Assert::instanceOf($events[0], SystemExceptionEvent::class);
        Assert::same($events[0]->exception, $exception);
    }

    /**
     * @param non-empty-string|null $writeFailureMessage
     */
    private function assertSafeWriteEvent(
        MessageDLQWrittenEvent $event,
        Payload $payload,
        string $handlerFailureMessage,
        ?string $writeFailureMessage = null,
    ): void {
        Assert::same([$event->routingKey, $event->groupName], ['high', 'workers']);
        $message = $event->getMessage();
        Assert::notSame(trim($message), '');
        $safeMessage = Assert::string($message)
            ->notContains(self::IDENTITY)
            ->notContains($payload->uuid)
            ->notContains($payload->target);
        if ($handlerFailureMessage !== '') {
            $safeMessage->notContains($handlerFailureMessage);
        }
        if ($writeFailureMessage !== null) {
            Assert::string($message)->notContains($writeFailureMessage);
        }
    }
}

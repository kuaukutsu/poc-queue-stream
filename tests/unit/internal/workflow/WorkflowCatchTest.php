<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\workflow;

use Amp\CancelledException;
use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\MessageDLQWrittenEvent;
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
use Revolt\EventLoop;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Throwable;

#[Test]
#[Covers(WorkflowCatch::class)]
final class WorkflowCatchTest
{
    private const string IDENTITY = '101-0';

    public function mapsDlqReasons(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $failure = new RuntimeException('Handler failed for this task');
        $exhaustedLink = new ScriptedRedisLink([[[self::IDENTITY, 'worker', 50, 3]], 1, 1, '201-0', 1, 1]);

        $invalid = $this->handleFailure(
            new ScriptedRedisLink([0, '201-0']),
            $payload,
            new WorkflowException('Bad payload'),
        );
        $timeout = $this->handleFailure(new ScriptedRedisLink([0, '201-0']), $payload, new CancelledException());
        $exhausted = $this->handleFailure($exhaustedLink, $payload, $failure);
        $handlerError = $this->handleFailure(
            new ScriptedRedisLink([0, '201-0']),
            $payload,
            $failure,
            maxExceededAttempts: 0,
        );

        $calls = $exhaustedLink->calls();
        Assert::same(array_column($calls, 0), ['XPENDING', 'COPY', 'expire', 'XADD', 'XACK', 'del']);
        Assert::same($calls[4][1], ['queue:high', 'workers', self::IDENTITY]);
        Assert::same($calls[5][1], [$calls[1][1][0]]);
        $results = [
            $this->writeEvents($invalid),
            $this->writeEvents($timeout),
            $this->writeEvents($exhausted),
            $this->writeEvents($handlerError),
        ];
        $reasons = array_map(
            static fn(MessageDLQWrittenEvent $event): string => $event->reason->value,
            array_merge(...$results),
        );
        Assert::same($reasons, ['invalid_payload', 'timeout', 'attempts_exhausted', 'handler_error']);
        Assert::same(array_map(count(...), $results), [1, 1, 1, 1]);
    }

    public function retriesBelowAttemptLimit(): void
    {
        $task = new QueueTask(QueueHandlerStub::class);
        $payload = Payload::fromTask($task);
        $queue = QueueContext::make(QueueSchemaStub::high);
        $link = new ScriptedRedisLink([
            [[self::IDENTITY, 'worker', 50, 2]],
            QueueMessage::makeMessage($task, $queue),
            'OK',
        ]);

        $subscriber = $this->handleFailure($link, $payload, new RuntimeException());

        $calls = $link->calls();
        Assert::same(array_column($calls, 0), ['XPENDING', 'get', 'set']);
        Assert::same($calls[2][1][0], $calls[1][1][0]);
        $serialized = $calls[2][1][1];
        Assert::string($serialized);
        Assert::same(QueueMessage::makeFromMessage($serialized)->context->attempt, 3);
        Assert::same($this->writeEvents($subscriber), []);
    }

    public function recordsOneWriteResult(): void
    {
        $payload = Payload::fromTask(new QueueTask(QueueHandlerStub::class));
        $handlerFailureMessage = 'Handler failed for this task';
        $writeFailureMessage = 'XADD rejected';
        $failure = new RuntimeException($handlerFailureMessage);
        $writeFailure = new RuntimeException($writeFailureMessage);
        $withId = new ScriptedRedisLink([0, '201-0']);
        $withoutId = new ScriptedRedisLink([1, 1, null]);
        $throwing = new ScriptedRedisLink([1, 1, $writeFailure]);

        $written = $this->handleFailure($withId, $payload, $failure, maxExceededAttempts: 0);
        $missingId = $this->handleFailure($withoutId, $payload, $failure, maxExceededAttempts: 0);
        $writeError = $this->handleFailure($throwing, $payload, $failure, maxExceededAttempts: 0);

        $calls = $withId->calls();
        Assert::same(array_column($calls, 0), ['COPY', 'XADD']);
        $fields = array_column(array_chunk(array_slice($calls[1][1], 2), 2), 1, 0);
        Assert::same($fields['uuid'], $payload->uuid);
        Assert::same(array_column($withoutId->calls(), 0), ['COPY', 'expire', 'XADD']);
        Assert::same(array_column($throwing->calls(), 0), ['COPY', 'expire', 'XADD']);
        $this->assertRuntimeException($writeError, $writeFailure);
        $results = [$this->writeEvents($written), $this->writeEvents($missingId), $this->writeEvents($writeError)];
        $events = array_merge(...$results);
        $outcomes = array_map(
            static fn(MessageDLQWrittenEvent $event): string => $event->outcome->value,
            $events,
        );
        Assert::same($outcomes, ['written', 'error', 'error']);
        Assert::same(array_map(count(...), $results), [1, 1, 1]);
        foreach ($events as $event) {
            Assert::same([$event->routingKey, $event->groupName], ['high', 'workers']);
            $message = $event->getMessage();
            Assert::notSame(trim($message), '');
            Assert::string($message)
                ->notContains(self::IDENTITY)
                ->notContains($payload->uuid)
                ->notContains($payload->target)
                ->notContains($handlerFailureMessage)
                ->notContains($writeFailureMessage);
        }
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
     */
    private function handleFailure(
        ScriptedRedisLink $link,
        Payload $payload,
        Throwable $failure,
        int $maxExceededAttempts = 3,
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
        );
        $workflow = new WorkflowCatch($stream, $maxExceededAttempts);

        $workflow($context, self::IDENTITY, $payload, $failure);
        EventLoop::run();

        return $subscriber;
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
        $events = array_column(array_filter(
            $subscriber->events(),
            static fn(array $record): bool => $record[0] === Event::RuntimeException,
        ), 1);
        Assert::count($events, 1);
        Assert::instanceOf($events[0], SystemExceptionEvent::class);
        Assert::same($events[0]->exception, $exception);
    }
}

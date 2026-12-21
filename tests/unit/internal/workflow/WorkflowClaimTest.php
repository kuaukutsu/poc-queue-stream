<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\workflow;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\event\AttemptOutcome;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\MessageAttemptFinishedEvent;
use kuaukutsu\poc\queue\stream\event\MessagesRedeliveredEvent;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\poc\queue\stream\internal\workflow\TaskHandler;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowCatch;
use kuaukutsu\poc\queue\stream\internal\workflow\WorkflowClaim;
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
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(WorkflowClaim::class)]
final class WorkflowClaimTest
{
    /**
     * @param list<non-empty-string>|null $deletedIds
     * @param array{}|null $emptyEntries
     */
    #[DataSet([['100-0'], []], 'response includes deleted IDs')]
    #[DataSet([null, []], 'legacy response without a deleted IDs list')]
    #[DataSet([null, null], 'nonterminal page with a null entry list')]
    public function countsClaimedEntriesOnly(?array $deletedIds, ?array $emptyEntries): void
    {
        $first = new QueueTask(QueueHandlerStub::class);
        $second = new QueueTask(QueueHandlerStub::class);
        $entries = [
            ['101-0', ['uuid', $first->getUuid(), 'target', $first->target]],
            ['102-0', ['uuid', $second->getUuid(), 'target', $second->target]],
        ];
        $queue = QueueContext::make(QueueSchemaStub::high);
        $emptyPage = ['101-0', $emptyEntries];
        $claimedPage = ['0-0', $entries];
        if ($deletedIds !== null) {
            $emptyPage[] = [];
            $claimedPage[] = $deletedIds;
        }
        $link = new ScriptedRedisLink([
            $emptyPage,
            $claimedPage,
            QueueMessage::makeMessage($first, $queue),
            QueueMessage::makeMessage($second, $queue),
            2,
            2,
        ]);
        $subscriber = new RecordingSubscriber(...Event::cases());

        $this->claim($link, $subscriber);

        $calls = $link->calls();
        Assert::same(array_column($calls, 0), ['XAUTOCLAIM', 'XAUTOCLAIM', 'get', 'get', 'XACK', 'del']);
        Assert::same([$calls[0][1][4], $calls[1][1][4]], ['0-0', '101-0']);
        Assert::same(array_slice($calls[4][1], 0, 2), ['queue:high', 'workers']);
        $acknowledgedIds = array_slice($calls[4][1], 2);
        sort($acknowledgedIds);
        Assert::same($acknowledgedIds, ['101-0', '102-0']);
        $names = array_column($subscriber->events(), 0);
        Assert::count(array_filter($names, static fn(Event $name): bool => $name === Event::MessageAttemptStarted), 2);
        $finished = $this->finishedAttempts($subscriber);
        Assert::count($finished, 2);
        Assert::same(array_column($finished, 'queueWaitSeconds'), [null, null]);
        $events = $this->redeliveryEvents($subscriber);
        $counts = array_column($events, 'count');
        Assert::same($counts, [2]);
        Assert::same([$events[0]->routingKey, $events[0]->groupName], ['high', 'workers']);
        Assert::same($events[0]->getMessage(), 'Messages redelivered.');
        Assert::same($subscriber->events()[0][1], $events[0]);
    }

    public function ignoresDeletedOnly(): void
    {
        $link = new ScriptedRedisLink([['0-0', [], ['100-0']]]);
        $subscriber = new RecordingSubscriber(...Event::cases());

        $this->claim($link, $subscriber);

        $events = $this->redeliveryEvents($subscriber);
        Assert::same($events, []);
        Assert::same(array_column($link->calls(), 0), ['XAUTOCLAIM']);
    }

    public function countsClaimedEntryWithMissingPayload(): void
    {
        $link = new ScriptedRedisLink([
            ['0-0', [['101-0', ['uuid', 'missing', 'target', QueueHandlerStub::class]]], []],
            null,
            1,
            0,
        ]);
        $subscriber = new RecordingSubscriber(...Event::cases());

        $this->claim($link, $subscriber);

        $finished = $this->finishedAttempts($subscriber);
        Assert::same(array_column($finished, 'outcome'), [AttemptOutcome::InvalidPayload]);
        Assert::same(array_column($this->redeliveryEvents($subscriber), 'count'), [1]);
    }

    private function claim(ScriptedRedisLink $link, RecordingSubscriber $subscriber): void
    {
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
        $claim = new WorkflowClaim(new TaskHandler($handler, static function (): void {
        }), $stream);

        $claim($context, new WorkflowCatch($stream));
        EventLoop::run();
    }

    /**
     * @return list<MessageAttemptFinishedEvent>
     */
    private function finishedAttempts(RecordingSubscriber $subscriber): array
    {
        $events = [];
        foreach ($subscriber->events() as [$name, $event]) {
            if ($name === Event::MessageAttemptFinished) {
                Assert::instanceOf($event, MessageAttemptFinishedEvent::class);
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @return list<MessagesRedeliveredEvent>
     */
    private function redeliveryEvents(RecordingSubscriber $subscriber): array
    {
        $events = [];
        foreach ($subscriber->events() as [$name, $event]) {
            if ($name->name === 'MessagesRedelivered') {
                Assert::instanceOf($event, MessagesRedeliveredEvent::class);
                $events[] = $event;
            }
        }

        return $events;
    }
}

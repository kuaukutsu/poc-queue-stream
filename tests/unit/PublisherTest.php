<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit;

use Amp\Redis\RedisClient;
use ArrayIterator;
use Exception;
use Generator;
use kuaukutsu\poc\queue\stream\Publisher;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use kuaukutsu\queue\core\exception\QueuePublishException;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use LogicException;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Publisher::class)]
final class PublisherTest
{
    public function storesPayloadBeforeAddingStreamEntry(): void
    {
        $schema = QueueSchemaStub::high;
        $context = QueueContext::make($schema)->withExternal(['requestId' => 'request-7']);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $link = new ScriptedRedisLink(['OK', '42-0']);
        $publisher = new Publisher(new RedisClient($link));

        $uuid = $publisher->push($schema, $task, $context);

        Assert::same($uuid, $task->getUuid());
        Assert::same($link->calls(), $this->publicationCalls($task, $context));
    }

    public function wrapsSerializationFailureWithoutCallingRedis(): never
    {
        $schema = QueueSchemaStub::high;
        $context = QueueContext::make($schema)->withExternal(['handler' => static function (): void {
        }]);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $link = new ScriptedRedisLink([]);
        $publisher = new Publisher(new RedisClient($link));

        Expect::exception(QueuePublishException::class)->withPrevious(Exception::class);

        try {
            $publisher->push($schema, $task, $context);

            throw new LogicException('Expected publication to throw.');
        } finally {
            Assert::same($link->calls(), []);
        }
    }

    public function wrapsPayloadWriteFailureWithoutAddingStreamEntry(): never
    {
        $schema = QueueSchemaStub::high;
        $context = QueueContext::make($schema);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $failure = new RuntimeException('set failed');
        $link = new ScriptedRedisLink([$failure]);
        $publisher = new Publisher(new RedisClient($link));

        Expect::exception(QueuePublishException::class)->withPrevious($failure);

        try {
            $publisher->push($schema, $task, $context);

            throw new LogicException('Expected publication to throw.');
        } catch (QueuePublishException $exception) {
            Assert::same($exception->getPrevious(), $failure);

            throw $exception;
        } finally {
            [$setCall] = $this->publicationCalls($task, $context);
            Assert::same($link->calls(), [$setCall]);
        }
    }

    #[DataSet([false], 'payload cleanup succeeds after stream failure')]
    #[DataSet([true], 'payload cleanup throws after stream failure')]
    public function cleansUpPayloadWhenStreamWriteThrows(bool $cleanupThrows): never
    {
        $schema = QueueSchemaStub::high;
        $context = QueueContext::make($schema);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $failure = new RuntimeException('xadd failed');
        $cleanupResponse = $cleanupThrows ? new RuntimeException('delete failed') : 1;
        $link = new ScriptedRedisLink(['OK', $failure, $cleanupResponse]);
        $publisher = new Publisher(new RedisClient($link));

        Expect::exception(QueuePublishException::class)->withPrevious($failure);

        try {
            $publisher->push($schema, $task, $context);

            throw new LogicException('Expected publication to throw.');
        } catch (QueuePublishException $exception) {
            Assert::same($exception->getPrevious(), $failure);

            throw $exception;
        } finally {
            Assert::same($link->calls(), [
                ...$this->publicationCalls($task, $context),
                ['del', [hash('xxh3', $task->getUuid() . 'high')]],
            ]);
        }
    }

    public function returnsNoIdsForEmptyBatch(): void
    {
        $link = new ScriptedRedisLink([]);
        $publisher = new Publisher(new RedisClient($link));

        $ids = $publisher->pushBatch(QueueSchemaStub::high, new ArrayIterator([]));

        Assert::same($ids, []);
        Assert::same($link->calls(), []);
    }

    public function returnsIdsForEveryTaskInBatch(): void
    {
        $schema = QueueSchemaStub::high;
        $context = QueueContext::make($schema);
        $first = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $second = new QueueTask(QueueHandlerStub::class, ['id' => 8]);
        $batch = (static function () use ($first, $second): Generator {
            yield $first;
            yield $second;
        })();
        $link = new ScriptedRedisLink(['OK', '42-0', 'OK', '43-0']);
        $publisher = new Publisher(new RedisClient($link));

        $ids = $publisher->pushBatch($schema, $batch, $context);

        Assert::same($ids, [$first->getUuid(), $second->getUuid()]);
        $calls = $link->calls();
        Assert::same(count($calls), 4);
        foreach ([$first, $second] as $task) {
            [$setCall, $addCall] = $this->publicationCalls($task, $context);
            $setIndex = array_search($setCall, $calls, true);
            $addIndex = array_search($addCall, $calls, true);

            Assert::true($setIndex !== false);
            Assert::true($addIndex !== false);
            Assert::true($setIndex < $addIndex);
        }
    }

    /**
     * @return list<array{string, list<int|string>}>
     */
    private function publicationCalls(QueueTask $task, QueueContext $context): array
    {
        $uuid = $task->getUuid();

        return [
            ['set', [hash('xxh3', $uuid . 'high'), QueueMessage::makeMessage($task, $context), 'EX', 600]],
            ['XADD', ['queue:high', 'MAXLEN', '~', 100_000, '*', 'uuid', $uuid, 'target', QueueHandlerStub::class]],
        ];
    }
}

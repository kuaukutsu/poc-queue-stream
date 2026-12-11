<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\stream;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\internal\stream\RedisPublish;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(RedisPublish::class)]
final class RedisPublishTest
{
    private const array PAYLOAD = ['uuid' => 'task-1', 'target' => 'Job'];

    public function addsWithDefaultApproximateLimit(): void
    {
        $link = new ScriptedRedisLink(['42-0']);
        $publish = new RedisPublish(new RedisClient($link), QueueSchemaStub::high);

        $id = $publish->add(self::PAYLOAD);

        Assert::same($id, '42-0');
        Assert::same($link->calls(), [
            ['XADD', ['queue:high', 'MAXLEN', '~', 100_000, '*', 'uuid', 'task-1', 'target', 'Job']],
        ]);
    }

    public function omitsLimitWhenDisabled(): void
    {
        $link = new ScriptedRedisLink(['42-0']);
        $publish = new RedisPublish(new RedisClient($link), QueueSchemaStub::high);

        $id = $publish->add(self::PAYLOAD, false);

        Assert::same($id, '42-0');
        Assert::same($link->calls(), [
            ['XADD', ['queue:high', '*', 'uuid', 'task-1', 'target', 'Job']],
        ]);
    }

    public function normalizesEmptyStreamId(): void
    {
        $link = new ScriptedRedisLink(['']);
        $publish = new RedisPublish(new RedisClient($link), QueueSchemaStub::high);

        $id = $publish->add(self::PAYLOAD);

        Assert::null($id);
        Assert::same($link->calls(), [
            ['XADD', ['queue:high', 'MAXLEN', '~', 100_000, '*', 'uuid', 'task-1', 'target', 'Job']],
        ]);
    }
}

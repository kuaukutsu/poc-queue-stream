<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\stream;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(RedisString::class)]
final class RedisStringTest
{
    public function returnsStoredZeroAsString(): void
    {
        $link = new ScriptedRedisLink(['0']);
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);

        Assert::same($redisString->get('task-1'), '0');
    }

    public function treatsEmptyStoredValueAsMissing(): void
    {
        $link = new ScriptedRedisLink(['']);
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);

        $value = $redisString->get('task-1');

        Assert::null($value);
        Assert::same($link->calls(), [
            ['get', [hash('xxh3', 'task-1high')]],
        ]);
    }

    public function setsDestinationExpiryAfterCopy(): void
    {
        $link = new ScriptedRedisLink([1, 1]);
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);
        $source = hash('xxh3', 'task-1high');
        $destination = hash('xxh3', 'task-2high');

        $copied = $redisString->copy('task-1', 'task-2', 60);

        Assert::true($copied);
        Assert::same($link->calls(), [
            ['COPY', [$source, $destination]],
            ['expire', [$destination, 60]],
        ]);
    }

    public function skipsExpiryWhenCopyMisses(): void
    {
        $link = new ScriptedRedisLink([0]);
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);
        $source = hash('xxh3', 'task-1high');
        $destination = hash('xxh3', 'task-2high');

        $copied = $redisString->copy('task-1', 'task-2', 60);

        Assert::false($copied);
        Assert::same($link->calls(), [
            ['COPY', [$source, $destination]],
        ]);
    }
}

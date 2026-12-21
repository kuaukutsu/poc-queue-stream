<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\stream;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(RedisString::class)]
final class RedisStringTest
{
    #[DataSet(['0', '0'], 'stored zero remains a string')]
    #[DataSet(['', null], 'empty stored value is missing')]
    public function readsStoredValue(string $response, ?string $expected): void
    {
        $link = new ScriptedRedisLink([$response]);
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);

        $value = $redisString->get('task-1');

        Assert::same($value, $expected);
        Assert::same($link->calls(), [
            ['get', [hash('xxh3', 'task-1high')]],
        ]);
    }

    #[DataSet([[1, 1], true, true], 'copied key receives destination expiry')]
    #[DataSet([[1, 0], false, true], 'expiry failure is returned after a successful copy')]
    #[DataSet([[0], false, false], 'missing source skips destination expiry')]
    /**
     * @param list<positive-int|0> $responses
     */
    public function copiesKeyAndSetsExpiryOnlyAfterSuccess(
        array $responses,
        bool $expectedReturn,
        bool $expectedExpire,
    ): void {
        $link = new ScriptedRedisLink(array_values($responses));
        $redisString = new RedisString(new RedisClient($link), QueueSchemaStub::high);
        $source = hash('xxh3', 'task-1high');
        $destination = hash('xxh3', 'task-2high');

        $copied = $redisString->copy('task-1', 'task-2', 60);

        Assert::same($copied, $expectedReturn);
        $calls = [['COPY', [$source, $destination]]];
        if ($expectedExpire) {
            $calls[] = ['expire', [$destination, 60]];
        }
        Assert::same($link->calls(), $calls);
    }
}

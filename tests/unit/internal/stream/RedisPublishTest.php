<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\stream;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\internal\stream\RedisPublish;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(RedisPublish::class)]
final class RedisPublishTest
{
    private const array PAYLOAD = ['uuid' => 'task-1', 'target' => 'Job'];

    #[DataSet(
        ['42-0', null, '42-0', ['queue:high', 'MAXLEN', '~', 100_000, '*', 'uuid', 'task-1', 'target', 'Job']],
        'default approximate stream limit',
    )]
    #[DataSet(
        ['42-0', false, '42-0', ['queue:high', '*', 'uuid', 'task-1', 'target', 'Job']],
        'stream limit disabled',
    )]
    #[DataSet(
        ['', null, null, ['queue:high', 'MAXLEN', '~', 100_000, '*', 'uuid', 'task-1', 'target', 'Job']],
        'empty stream ID becomes null',
    )]
    /**
     * @param false|null $limit
     * @param list<string|int> $expectedArguments
     */
    public function addsPayload(
        string $response,
        ?false $limit,
        ?string $expectedId,
        array $expectedArguments,
    ): void {
        $link = new ScriptedRedisLink([$response]);
        $publish = new RedisPublish(new RedisClient($link), QueueSchemaStub::high);

        $id = $limit === null
            ? $publish->add(self::PAYLOAD)
            : $publish->add(self::PAYLOAD, $limit);

        Assert::same($id, $expectedId);
        Assert::same($link->calls(), [
            ['XADD', $expectedArguments],
        ]);
    }
}

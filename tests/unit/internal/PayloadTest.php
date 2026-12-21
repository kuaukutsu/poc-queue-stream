<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal;

use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\queue\core\QueueTask;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(Payload::class)]
final class PayloadTest
{
    public function mapsTaskToStreamFields(): void
    {
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);

        $payload = Payload::fromTask($task);

        Assert::same($payload->toArray(), ['uuid' => $task->getUuid(), 'target' => QueueHandlerStub::class]);
    }

    #[DataSet(
        [['target', 'Job', 'extra', 'ignored', 'uuid', 'task-1'], ['uuid' => 'task-1', 'target' => 'Job']],
        'fields appear in any order and unknown fields are ignored',
    )]
    #[DataSet([[], ['uuid' => 'unknown', 'target' => 'unknown']], 'missing fields use defaults')]
    #[DataSet(
        [['uuid', 'task-1', 'target'], ['uuid' => 'task-1', 'target' => 'unknown']],
        'trailing field without a value is ignored',
    )]
    #[DataSet(
        [['uuid', 'old', 'uuid', 'new', 'target', 'Job'], ['uuid' => 'new', 'target' => 'Job']],
        'last duplicate field value wins',
    )]
    /**
     * @param list<string> $fields
     * @param array{uuid: string, target: string} $expected
     */
    public function readsPayloadFields(array $fields, array $expected): void
    {
        $payload = Payload::fromPayload(array_values($fields));

        Assert::same($payload->toArray(), $expected);
    }
}

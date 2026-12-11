<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal;

use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\queue\core\QueueTask;
use Testo\Assert;
use Testo\Codecov\Covers;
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

    public function readsFieldsInAnyOrder(): void
    {
        $payload = Payload::fromPayload(['target', 'Job', 'extra', 'ignored', 'uuid', 'task-1']);

        Assert::same($payload->toArray(), ['uuid' => 'task-1', 'target' => 'Job']);
    }

    public function defaultsMissingFields(): void
    {
        $payload = Payload::fromPayload([]);

        Assert::same($payload->toArray(), ['uuid' => 'unknown', 'target' => 'unknown']);
    }

    public function ignoresTrailingFieldWithoutValue(): void
    {
        $payload = Payload::fromPayload(['uuid', 'task-1', 'target']);

        Assert::same($payload->toArray(), ['uuid' => 'task-1', 'target' => 'unknown']);
    }

    public function usesLastValueForDuplicateField(): void
    {
        $payload = Payload::fromPayload(['uuid', 'old', 'uuid', 'new', 'target', 'Job']);

        Assert::same($payload->toArray(), ['uuid' => 'new', 'target' => 'Job']);
    }
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit;

use kuaukutsu\poc\queue\stream\StreamOptions;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(StreamOptions::class)]
final class StreamOptionsTest
{
    public function setsStreamDefaults(): void
    {
        $options = new StreamOptions('worker-1', 'workers');

        Assert::same(
            [
                $options->consumerName,
                $options->groupName,
                $options->batchSize,
                $options->minIdleTime,
                $options->timeoutBlocking,
                $options->templateDLQ,
            ],
            ['worker-1', 'workers', 25, 60_000, 5_000, '%s:dlq'],
        );
    }

    public function preservesExplicitOptions(): void
    {
        $options = new StreamOptions('worker-2', 'other', 1, 750, 100, 'failed:%s');

        Assert::same(
            [
                $options->consumerName,
                $options->groupName,
                $options->batchSize,
                $options->minIdleTime,
                $options->timeoutBlocking,
                $options->templateDLQ,
            ],
            ['worker-2', 'other', 1, 750, 100, 'failed:%s'],
        );
    }
}

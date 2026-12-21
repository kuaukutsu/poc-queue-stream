<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit;

use kuaukutsu\poc\queue\stream\StreamOptions;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Test]
#[Covers(StreamOptions::class)]
final class StreamOptionsTest
{
    #[DataSet([
        ['worker-1', 'workers'],
        ['worker-1', 'workers', 25, 60_000, 5_000, '%s:dlq'],
    ], 'constructor defaults')]
    #[DataSet([
        ['worker-2', 'other', 1, 750, 100, 'failed:%s'],
        ['worker-2', 'other', 1, 750, 100, 'failed:%s'],
    ], 'explicit stream options')]
    /**
     * @param array{string, string}|array{string, string, int, int, int, string} $constructorArguments
     * @param array{string, string, int, int, int, string} $expected
     */
    public function exposesStreamOptions(array $constructorArguments, array $expected): void
    {
        $options = new StreamOptions(...$constructorArguments);

        Assert::same(
            [
                $options->consumerName,
                $options->groupName,
                $options->batchSize,
                $options->minIdleTime,
                $options->timeoutBlocking,
                $options->templateDLQ,
            ],
            $expected,
        );
    }
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\internal\workflow;

use kuaukutsu\poc\queue\stream\internal\workflow\AttemptTiming;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(AttemptTiming::class)]
final class AttemptTimingTest
{
    public function reportsZeroWaitAtTheEntryTimestamp(): void
    {
        $wait = AttemptTiming::queueWaitSeconds('1234-9', 1.234);

        Assert::same($wait, 0.0);
    }
}

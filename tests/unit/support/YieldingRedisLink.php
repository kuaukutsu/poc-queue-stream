<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\support;

use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use Override;

use function Amp\delay;

final class YieldingRedisLink implements RedisLink
{
    private float $elapsedSeconds = 0.0;

    public function __construct(
        private readonly RedisLink $link,
        private readonly float $yieldSeconds,
    ) {
    }

    /**
     * @param array<int|float|string> $parameters
     */
    #[Override]
    public function execute(string $command, array $parameters): RedisResponse
    {
        $started = hrtime(true);
        delay($this->yieldSeconds);
        $this->elapsedSeconds = (hrtime(true) - $started) / 1e9;

        return $this->link->execute($command, $parameters);
    }

    public function getElapsedSeconds(): float
    {
        return $this->elapsedSeconds;
    }
}

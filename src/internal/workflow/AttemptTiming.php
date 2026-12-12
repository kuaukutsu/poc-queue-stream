<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal\workflow;

/**
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final class AttemptTiming
{
    private function __construct()
    {
    }

    public static function queueWaitSeconds(string $identity, float $nowSeconds): ?float
    {
        preg_match('/\A(?<milliseconds>[0-9]+)-[0-9]+\z/', $identity, $parts);
        if (!isset($parts['milliseconds'])) {
            return null;
        }

        $seconds = $nowSeconds - floatval($parts['milliseconds']) / 1000.0;

        return $seconds >= 0 ? $seconds : null;
    }
}

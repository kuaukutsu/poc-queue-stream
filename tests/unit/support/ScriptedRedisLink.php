<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\support;

use Amp\Redis\Connection\RedisLink;
use Amp\Redis\Protocol\RedisResponse;
use LogicException;
use Override;
use Throwable;

final class ScriptedRedisLink implements RedisLink
{
    /**
     * @var list<array{string, array<int|float|string>}>
     */
    private array $calls = [];

    /**
     * @param list<int|string|list<mixed>|null|Throwable> $responses
     */
    public function __construct(private readonly array $responses)
    {
    }

    /**
     * @throws LogicException If no response was scripted for the call.
     * @throws Throwable If the script supplies an exception for the call.
     */
    #[Override]
    public function execute(string $command, array $parameters): RedisResponse
    {
        $index = count($this->calls);
        $this->calls[] = [$command, $parameters];

        if (!array_key_exists($index, $this->responses)) {
            throw new LogicException("No response scripted for Redis command {$command} at index {$index}");
        }

        $response = $this->responses[$index];
        if ($response instanceof Throwable) {
            throw $response;
        }

        return new class ($response) implements RedisResponse
        {
            /**
             * @param int|string|list<mixed>|null $value
             */
            public function __construct(private readonly int|string|array|null $value)
            {
            }

            /**
             * @return int|string|list<mixed>|null
             */
            #[Override]
            public function unwrap(): int|string|array|null
            {
                return $this->value;
            }
        };
    }

    /**
     * @return list<array{string, array<int|float|string>}>
     */
    public function calls(): array
    {
        return $this->calls;
    }
}

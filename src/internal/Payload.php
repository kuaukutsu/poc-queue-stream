<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal;

use kuaukutsu\queue\core\QueueTask;

/**
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final readonly class Payload
{
    /**
     * @param non-empty-string $uuid
     * @param non-empty-string $target
     */
    private function __construct(
        public string $uuid,
        public string $target,
    ) {
    }

    public static function fromTask(QueueTask $task): self
    {
        return new self(
            uuid: $task->getUuid(),
            target: $task->target,
        );
    }

    /**
     * @param list<string> $payload Flat Redis stream entry with alternating field names and values.
     */
    public static function fromPayload(array $payload): self
    {
        $uuid = 'unknown';
        $target = 'unknown';
        foreach (array_chunk($payload, 2) as $pair) {
            if (isset($pair[1])) {
                [$field, $value] = $pair;

                /**
                 * @var non-empty-string $value
                 */
                match ($field) {
                    'uuid' => $uuid = $value,
                    'target' => $target = $value,
                    default => null,
                };
            }
        }

        return new self(uuid: $uuid, target: $target);
    }

    /**
     * @return array{"uuid": non-empty-string, "target": non-empty-string}
     */
    public function toArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'target' => $this->target,
        ];
    }
}

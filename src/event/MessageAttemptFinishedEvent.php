<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

use Override;

/**
 * @api
 */
final readonly class MessageAttemptFinishedEvent implements EventInterface
{
    public function __construct(
        public string $routingKey,
        public string $groupName,
        public AttemptOutcome $outcome,
        public float $durationSeconds,
        public ?float $queueWaitSeconds,
        public ?int $attempt,
    ) {
    }

    #[Override]
    public function getMessage(): string
    {
        return 'Message attempt finished.';
    }
}

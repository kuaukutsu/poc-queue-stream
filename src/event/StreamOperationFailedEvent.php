<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

use Override;

/**
 * Reports a stream command exception or an acknowledgement count below the number of unique IDs requested.
 *
 * @api
 */
final readonly class StreamOperationFailedEvent implements EventInterface
{
    /**
     * @param ?int $requested Number of unique IDs sent to XACK. Null for read operations.
     * @param ?int $acknowledged XACK reply. Null when the command has no reply count.
     */
    public function __construct(
        public string $routingKey,
        public string $groupName,
        public StreamOperation $operation,
        public StreamFailureReason $reason,
        public ?int $requested,
        public ?int $acknowledged,
    ) {
    }

    #[Override]
    public function getMessage(): string
    {
        return 'Stream operation failed.';
    }
}

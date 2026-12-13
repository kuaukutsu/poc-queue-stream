<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

use Override;

/**
 * Reports the result of a dead letter write attempt. Written indicates that Redis returned a stream entry ID.
 *
 * @api
 */
final readonly class MessageDLQWrittenEvent implements EventInterface
{
    public function __construct(
        public string $routingKey,
        public string $groupName,
        public DlqOutcome $outcome,
        public DlqReason $reason,
    ) {
    }

    #[Override]
    public function getMessage(): string
    {
        return 'Dead letter write result.';
    }
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

use Override;

/**
 * @api
 */
final readonly class MessagesRedeliveredEvent implements EventInterface
{
    /**
     * @param positive-int $count
     */
    public function __construct(
        public string $routingKey,
        public string $groupName,
        public int $count,
    ) {
    }

    #[Override]
    public function getMessage(): string
    {
        return 'Messages redelivered.';
    }
}

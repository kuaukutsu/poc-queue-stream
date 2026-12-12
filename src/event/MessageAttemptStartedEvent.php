<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

use Override;

/**
 * @api
 */
final readonly class MessageAttemptStartedEvent implements EventInterface
{
    public function __construct(public string $routingKey, public string $groupName)
    {
    }

    #[Override]
    public function getMessage(): string
    {
        return 'Message attempt started.';
    }
}

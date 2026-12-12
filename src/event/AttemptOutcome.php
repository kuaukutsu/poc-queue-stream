<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

/**
 * @api
 */
enum AttemptOutcome: string
{
    case Returned = 'returned';

    case Error = 'error';

    case Timeout = 'timeout';

    case InvalidPayload = 'invalid_payload';
}

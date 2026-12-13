<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

/**
 * @api
 */
enum DlqReason: string
{
    case InvalidPayload = 'invalid_payload';

    case Timeout = 'timeout';

    case AttemptsExhausted = 'attempts_exhausted';

    case HandlerError = 'handler_error';
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

/**
 * @api
 */
enum StreamFailureReason: string
{
    case Exception = 'exception';

    case AckMismatch = 'ack_mismatch';
}

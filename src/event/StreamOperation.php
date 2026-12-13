<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

/**
 * @api
 */
enum StreamOperation: string
{
    case XReadGroup = 'XREADGROUP';

    case XAutoClaim = 'XAUTOCLAIM';

    case XAck = 'XACK';
}

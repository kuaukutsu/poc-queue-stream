<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\event;

/**
 * @api
 */
enum DlqOutcome: string
{
    case Written = 'written';

    case Error = 'error';
}

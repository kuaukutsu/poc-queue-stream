<?php

declare(strict_types=1);

use Amp\Redis\RedisConfig;
use DI\Container;
use kuaukutsu\poc\queue\stream\Builder;
use kuaukutsu\poc\queue\stream\internal\FactoryProxy;

require __DIR__ . '/../vendor/autoload.php';

$container = new Container();
$builder = (new Builder(new FactoryProxy($container)))
    ->withConfig(
        RedisConfig::fromUri('tcp://redis:6379'),
    );

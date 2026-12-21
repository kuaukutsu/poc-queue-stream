<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream;

use Amp\Redis\RedisConfig;
use Amp\Redis\RedisException;
use Closure;
use InvalidArgumentException;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\EventSubscriberInterface;
use kuaukutsu\queue\core\BuilderInterface;
use kuaukutsu\queue\core\handler\FactoryInterface;
use kuaukutsu\queue\core\handler\HandlerInterface;
use kuaukutsu\queue\core\handler\Pipeline;
use kuaukutsu\queue\core\interceptor\InterceptorInterface;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Throwable;

use function Amp\Redis\createRedisClient;

/**
 * @api
 */
final class Builder implements BuilderInterface
{
    private RedisConfig $config;

    private StreamOptions $options;

    private HandlerInterface $handler;

    /**
     * @var list<class-string>
     */
    private array $allowedPayloadClasses = [];

    /**
     * @var EventSubscriberInterface[]
     */
    private array $eventSubscribers = [];

    /**
     * @var ?Closure(?string, Throwable):void
     */
    private ?Closure $catch = null;

    /**
     * @throws RedisException
     */
    public function __construct(
        FactoryInterface $factory,
        ?HandlerInterface $handler = null,
    ) {
        // redis://user:secret@localhost:6379/0
        $this->config = RedisConfig::fromUri('redis://localhost:6379');
        $this->handler = $handler ?? new Pipeline($factory);
        $this->options = new StreamOptions(
            consumerName: uniqid('consumer:', true),
            groupName: 'worker',
        );
    }

    public function withConfig(RedisConfig $config): self
    {
        $clone = clone $this;
        $clone->config = $config;

        return $clone;
    }

    public function withStreamOptions(StreamOptions $options): self
    {
        $clone = clone $this;
        $clone->options = $options;

        return $clone;
    }

    /**
     * Return a copy with the specified payload classes and enums allowed when decoding trusted messages,
     * including nested values. By default, the consumer allows no additional classes.
     *
     * @param list<class-string> $allowedPayloadClasses
     */
    #[Override]
    public function withAllowedPayloadClasses(array $allowedPayloadClasses): self
    {
        $clone = clone $this;
        $clone->allowedPayloadClasses = $allowedPayloadClasses;

        return $clone;
    }

    public function withSubscribers(EventSubscriberInterface ...$subscribers): self
    {
        $clone = clone $this;
        $clone->eventSubscribers = $subscribers;

        return $clone;
    }

    #[Override]
    public function withCatch(Closure $catch): BuilderInterface
    {
        $clone = clone $this;
        $clone->catch = $catch;

        return $clone;
    }

    /**
     * @param InterceptorInterface|class-string<InterceptorInterface> ...$interceptors
     * @throws InvalidArgumentException
     * @throws ContainerExceptionInterface
     */
    #[Override]
    public function withInterceptors(InterceptorInterface|string ...$interceptors): self
    {
        $clone = clone $this;
        $clone->handler = $this->handler->withInterceptors(...$interceptors);

        return $clone;
    }

    #[Override]
    public function buildPublisher(): Publisher
    {
        return new Publisher(createRedisClient($this->config));
    }

    #[Override]
    public function buildConsumer(): Consumer
    {
        return new Consumer(
            createRedisClient($this->config),
            $this->options,
            new EventDispatcher($this->eventSubscribers),
            $this->handler,
            $this->catch,
            allowedPayloadClasses: $this->allowedPayloadClasses,
        );
    }
}

<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\interceptor;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\interceptor\ExactlyOnceInterceptor;
use kuaukutsu\poc\queue\stream\tests\stub\QueueHandlerStub;
use kuaukutsu\poc\queue\stream\tests\stub\QueueSchemaStub;
use kuaukutsu\poc\queue\stream\tests\unit\support\ScriptedRedisLink;
use kuaukutsu\queue\core\handler\HandlerInterface;
use kuaukutsu\queue\core\interceptor\InterceptorInterface;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use Override;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(ExactlyOnceInterceptor::class)]
final class ExactlyOnceInterceptorTest
{
    public function handlesOnlyFirstDeliveryForSameAttempt(): void
    {
        $context = QueueContext::make(QueueSchemaStub::high);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $message = QueueMessage::makeFromMessage(QueueMessage::makeMessage($task, $context));
        $link = new ScriptedRedisLink(['OK', null]);
        $interceptor = new ExactlyOnceInterceptor(new RedisClient($link));
        $handled = [];
        $handler = $this->recordingHandler($handled);

        $interceptor->intercept($message, $handler);
        Assert::same($handled, [$message]);

        $interceptor->intercept($message, $handler);

        $command = ['set', [$message->getIdempotencyKey(), '1', 'EX', 180, 'NX']];
        Assert::same($handled, [$message]);
        Assert::same($link->calls(), [$command, $command]);
    }

    public function handlesNextAttemptUsingAnotherKey(): void
    {
        $context = QueueContext::make(QueueSchemaStub::high);
        $task = new QueueTask(QueueHandlerStub::class, ['id' => 7]);
        $first = QueueMessage::makeFromMessage(QueueMessage::makeMessage($task, $context));
        $second = QueueMessage::makeFromMessage(QueueMessage::makeMessage($task, $context->incrAttempt()));
        $link = new ScriptedRedisLink(['OK', 'OK']);
        $interceptor = new ExactlyOnceInterceptor(new RedisClient($link), 60);
        $handled = [];
        $handler = $this->recordingHandler($handled);

        $interceptor->intercept($first, $handler);
        $interceptor->intercept($second, $handler);

        $uuid = $task->getUuid();
        Assert::same($handled, [$first, $second]);
        Assert::same($link->calls(), [
            ['set', ['1.' . $uuid, '1', 'EX', 60, 'NX']],
            ['set', ['2.' . $uuid, '1', 'EX', 60, 'NX']],
        ]);
    }

    /**
     * @param list<QueueMessage> $handled
     */
    private function recordingHandler(array &$handled): HandlerInterface
    {
        return new class ($handled) implements HandlerInterface
        {
            /**
             * @param list<QueueMessage> $handled
             */
            public function __construct(private array &$handled)
            {
            }

            #[Override]
            public function withInterceptors(InterceptorInterface ...$interceptors): self
            {
                return $this;
            }

            #[Override]
            public function handle(QueueMessage $message): void
            {
                $this->handled[] = $message;
            }
        };
    }
}

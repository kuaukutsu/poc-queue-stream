<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal\workflow;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use kuaukutsu\poc\queue\stream\event\AttemptOutcome;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\MessageAttemptFinishedEvent;
use kuaukutsu\poc\queue\stream\event\MessageAttemptStartedEvent;
use kuaukutsu\poc\queue\stream\exception\WorkflowException;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\queue\core\handler\HandlerInterface;
use kuaukutsu\queue\core\QueueMessage;
use Throwable;

use function Amp\async;

/**
 * @note если задан обработчик исключений (tryCatch), считаем что отвественность за ошибки лежит на клиенте.
 * Иначе пробуем несколько раз выполнить, и перекидываем в DLQ.
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final readonly class TaskHandler
{
    /**
     * @param ?Closure(?string, Throwable):void $catch
     * @param list<class-string> $allowedPayloadClasses
     */
    public function __construct(
        private HandlerInterface $handler,
        private ?Closure $catch,
        private array $allowedPayloadClasses = [],
    ) {
    }

    /**
     * @param non-empty-string $identity
     * @param Closure(Context, non-empty-string, Payload, Throwable):void $catchHandle
     * @return bool Whether the workflow should acknowledge the entry.
     * @throws Throwable If loading the stored payload fails.
     */
    public function run(
        Context $context,
        string $identity,
        Payload $payload,
        Closure $catchHandle,
        bool $reclaimed,
    ): bool {
        $nowSeconds = microtime(true);
        $startedAt = hrtime(true);
        $routingKey = $context->schema->getRoutingKey();
        $context->trigger(
            Event::MessageAttemptStarted,
            new MessageAttemptStartedEvent($routingKey, $context->groupName),
        );

        $outcome = AttemptOutcome::Error;
        $attempt = null;
        $failure = null;

        try {
            $message = $context->getData($payload->uuid);
            if ($message === null || $message === '') {
                $outcome = AttemptOutcome::InvalidPayload;
                $failure = new WorkflowException("[$payload->uuid] The payload message must not be empty.");
            } else {
                try {
                    $queueMessage = QueueMessage::makeFromMessage(
                        $message,
                        allowedClasses: $this->allowedPayloadClasses,
                    );
                } catch (Throwable $failure) {
                    $outcome = AttemptOutcome::InvalidPayload;
                }
            }

            if (isset($queueMessage)) {
                $attempt = $queueMessage->context->attempt;
                $cancellation = null;
                if ($queueMessage->context->timeout > 0) {
                    $cancellation = new TimeoutCancellation($queueMessage->context->timeout);
                }

                try {
                    async($this->handler->handle(...), $queueMessage)->await($cancellation);
                    $outcome = AttemptOutcome::Returned;
                } catch (Throwable $failure) {
                    $outcome = $failure instanceof CancelledException ? AttemptOutcome::Timeout : AttemptOutcome::Error;
                }
            }
        } finally {
            $durationSeconds = fdiv(hrtime(true) - $startedAt, 1e9);
            $context->trigger(
                Event::MessageAttemptFinished,
                new MessageAttemptFinishedEvent(
                    $routingKey,
                    $context->groupName,
                    $outcome,
                    $durationSeconds,
                    $reclaimed ? null : $this->queueWaitSeconds($identity, $nowSeconds),
                    $attempt,
                ),
            );
        }

        if (!$failure instanceof Throwable || $this->tryCatch($message, $failure)) {
            return true;
        }

        if ($outcome === AttemptOutcome::InvalidPayload && $message !== null && $message !== '') {
            $failure = new WorkflowException("[$payload->uuid] The payload message is corrupted.", $failure);
        }

        $this->handleCatch($catchHandle, $context, $identity, $payload, $failure);

        return $outcome !== AttemptOutcome::Error;
    }

    private function queueWaitSeconds(string $identity, float $nowSeconds): ?float
    {
        preg_match('/\A(?<milliseconds>[0-9]+)-[0-9]+\z/', $identity, $parts);
        if (!isset($parts['milliseconds'])) {
            return null;
        }

        $seconds = $nowSeconds - floatval($parts['milliseconds']) / 1000.0;

        return $seconds >= 0 ? $seconds : null;
    }

    private function tryCatch(?string $message, Throwable $throwable): bool
    {
        if (is_callable($this->catch)) {
            async($this->catch, $message, $throwable);

            return true;
        }

        return false;
    }

    /**
     * @param Closure(Context, non-empty-string, Payload, Throwable):void $handle
     * @param non-empty-string $identity
     */
    private function handleCatch(
        Closure $handle,
        Context $context,
        string $identity,
        Payload $payload,
        Throwable $exception,
    ): void {
        $context->defer(
            static function (string $callbackId) use (
                $handle,
                $context,
                $identity,
                $payload,
                $exception,
            ): void {
                $handle($context, $identity, $payload, $exception);
                $context->done($callbackId);
            },
        );
    }
}

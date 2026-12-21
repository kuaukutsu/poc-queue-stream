<?php

/** @noinspection PhpRedundantCatchClauseInspection */

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal\workflow;

use Amp\CancelledException;
use kuaukutsu\poc\queue\stream\event\DlqOutcome;
use kuaukutsu\poc\queue\stream\event\DlqReason;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\MessageDLQWrittenEvent;
use kuaukutsu\poc\queue\stream\event\MessageErrorEvent;
use kuaukutsu\poc\queue\stream\event\SystemExceptionEvent;
use kuaukutsu\poc\queue\stream\exception\WorkflowException;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use kuaukutsu\queue\core\QueueMessage;
use Throwable;

use function Amp\async;

/**
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final readonly class WorkflowCatch
{
    /**
     * @param non-negative-int $maxExceededAttempts
     * @param list<class-string> $allowedPayloadClasses
     */
    public function __construct(
        private RedisConsume $stream,
        private int $maxExceededAttempts = 3,
        private array $allowedPayloadClasses = [],
    ) {
    }

    /**
     * @param non-empty-string $identity
     * @throws Throwable If flushing acknowledgements fails after the message exhausts its delivery attempts.
     */
    public function __invoke(Context $ctx, string $identity, Payload $payload, Throwable $exception): void
    {
        if ($exception instanceof WorkflowException) {
            $ctx->trigger(
                Event::MessageCorruptedError,
                new MessageErrorEvent($payload, $exception),
            );

            $this->dlq($ctx, $identity, $payload, $exception->getMessage(), DlqReason::InvalidPayload);

            return;
        }

        if ($exception instanceof CancelledException) {
            $ctx->trigger(
                Event::MessageTimeoutCancellation,
                new MessageErrorEvent($payload, $exception),
            );

            $this->dlq($ctx, $identity, $payload, $exception->getMessage(), DlqReason::Timeout);

            return;
        }

        if ($this->maxExceededAttempts === 0) {
            $ctx->trigger(
                Event::MessageHandleError,
                new MessageErrorEvent($payload, $exception),
            );

            $this->dlq($ctx, $identity, $payload, $exception->getMessage(), DlqReason::HandlerError);

            return;
        }

        $attempts = $this->attempts($ctx, $this->stream, $identity);
        $ctx->trigger(
            Event::MessageHandleError,
            new MessageErrorEvent($payload, $exception, $attempts),
        );

        if ($attempts >= $this->maxExceededAttempts) {
            $this->dlq(
                $ctx,
                $identity,
                $payload,
                sprintf(
                    '[%d] The number of attempts has been exceeded. %s',
                    $attempts,
                    $exception->getMessage(),
                ),
                DlqReason::AttemptsExhausted,
            );

            $ctx->setAck($identity, $payload->uuid);
            $ctx->sendAck();

            return;
        }

        $this->incrAttempt($ctx, $payload, $attempts);
    }

    private function dlq(Context $ctx, string $identity, Payload $payload, string $reason, DlqReason $category): void
    {
        $outcome = DlqOutcome::Error;

        try {
            $dlqIdentity = $this->stream->addDLQ(
                [
                    'id' => $identity,
                    'reason' => $reason,
                    'uuid' => $this->copyData($ctx, $payload),
                    'target' => $payload->target,
                ],
            );
            if ($dlqIdentity !== null) {
                $outcome = DlqOutcome::Written;
            }
        } catch (Throwable $exception) {
            $ctx->trigger(
                Event::RuntimeException,
                new SystemExceptionEvent($exception),
            );
        }

        $ctx->trigger(
            Event::MessageDLQWritten,
            new MessageDLQWrittenEvent($ctx->schema->getRoutingKey(), $ctx->groupName, $outcome, $category),
        );
    }

    /**
     * @return non-empty-string
     */
    private function copyData(Context $ctx, Payload $payload): string
    {
        $newUuid = preg_replace('/^\w{8}/', '0000000d', $payload->uuid);
        if (is_string($newUuid) === false || empty($newUuid)) {
            $newUuid = '0000000d' . $payload->uuid;
        }

        return $ctx->copyData($payload->uuid, $newUuid, 1800) ? $newUuid : $payload->uuid;
    }

    /**
     * @param positive-int $currentAttempt
     */
    private function incrAttempt(Context $ctx, Payload $payload, int $currentAttempt): void
    {
        $message = $ctx->getData($payload->uuid);
        if ($message === null || $message === '') {
            return;
        }

        try {
            $queueMessage = QueueMessage::makeFromMessage($message, allowedClasses: $this->allowedPayloadClasses);
            $ctx->setData(
                $payload->uuid,
                QueueMessage::makeMessage(
                    $queueMessage->task,
                    $queueMessage->context->incrAttempt(++$currentAttempt),
                ),
            );
        } catch (Throwable $exception) {
            $ctx->trigger(
                Event::RuntimeException,
                new SystemExceptionEvent($exception),
            );
        }
    }

    /**
     * @param non-empty-string $identity
     * @return positive-int
     */
    private function attempts(Context $ctx, RedisConsume $command, string $identity): int
    {
        /**
         * @psalm-var Closure(Context, RedisConsume, non-empty-string): positive-int $fn
         */
        static $fn = static function (Context $ctx, RedisConsume $command, string $identity): int {
            /** @var non-empty-string $identity */
            try {
                $pending = $command->pending($identity);

                return max(1, $pending['deliveryCount']);
            } catch (Throwable $exception) {
                $ctx->trigger(
                    Event::RuntimeException,
                    new SystemExceptionEvent($exception),
                );
            }

            return 1;
        };

        /**
         * @phpstan-var positive-int
         */
        return $ctx->awaitFuture(async($fn(...), $ctx, $command, $identity)) ?? 1;
    }
}

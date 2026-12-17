<?php

/** @noinspection PhpRedundantCatchClauseInspection */

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal\workflow;

use Closure;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\MessagesRedeliveredEvent;
use kuaukutsu\poc\queue\stream\event\StreamOperation;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use Throwable;

use function Amp\async;

/**
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final readonly class WorkflowClaim
{
    public function __construct(
        private TaskHandler $action,
        private RedisConsume $stream,
    ) {
    }

    /**
     * @throws Throwable If a stream operation or message processing fails.
     */
    public function __invoke(Context $ctx, WorkflowCatch $catch): void
    {
        $action = $this->action->run(...);

        /**
         * @psalm-var Closure(Context, string, Payload, callable, callable): void $workflow
         */
        static $workflow = static function (
            Context $ctx,
            string $identity,
            Payload $payload,
            callable $action,
            callable $catch,
        ): void {
            /** @var non-empty-string $identity */
            if ($action($ctx, $identity, $payload, $catch(...), true)) {
                $ctx->setAck($identity, $payload->uuid);
            }
        };

        $cursor = '0-0';
        do {
            $batch = $ctx->awaitOperation(fn() => $this->stream->autoclaim($cursor), StreamOperation::XAutoClaim);
            if (!isset($batch[0])) {
                return;
            }

            $cursor = $batch[0];
            $entries = $batch[1] ?? [];
            $count = count($entries);
            if ($count > 0) {
                $ctx->trigger(
                    Event::MessagesRedelivered,
                    new MessagesRedeliveredEvent($ctx->schema->getRoutingKey(), $ctx->groupName, $count),
                );
            }

            $list = [];
            foreach ($entries as [$identity, $payload]) {
                $list[] = async($workflow(...), $ctx, $identity, Payload::fromPayload($payload), $action, $catch);
            }

            if ($list !== []) {
                $ctx->awaitFutures($list);
                $ctx->sendAck();
            }
        } while ($cursor !== '0-0');
    }
}

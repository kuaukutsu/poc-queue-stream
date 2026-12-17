<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\internal\workflow;

use Closure;
use kuaukutsu\poc\queue\stream\event\StreamOperation;
use kuaukutsu\poc\queue\stream\internal\Context;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisConsume;
use Throwable;

use function Amp\async;

/**
 * @psalm-internal kuaukutsu\poc\queue\stream
 */
final readonly class WorkflowMain
{
    public function __construct(
        private TaskHandler $action,
        private RedisConsume $stream,
    ) {
    }

    /**
     * @throws Throwable If a stream operation or message processing fails.
     */
    public function __invoke(Context $ctx, WorkflowClaim $claim, WorkflowCatch $catch): void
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
            if ($action($ctx, $identity, $payload, $catch(...), false)) {
                $ctx->setAck($identity, $payload->uuid);
            }
        };

        $lastAction = time();

        while (true) {
            $batch = $ctx->awaitOperation($this->stream->read(...), StreamOperation::XReadGroup);
            if ($batch === null) {
                return;
            }

            $list = [];
            foreach ($batch[0][1] ?? [] as [$identity, $payload]) {
                $list[] = async($workflow(...), $ctx, $identity, Payload::fromPayload($payload), $action, $catch);
            }

            if ($list === []) {
                $this->autoclaim($ctx, $claim, $catch, $lastAction);

                continue;
            }

            $ctx->awaitFutures($list);
            $ctx->sendAck();
        }
    }

    private function autoclaim(Context $ctx, WorkflowClaim $claim, WorkflowCatch $catch, int &$lastAction): void
    {
        if ($lastAction < strtotime('-30 seconds')) {
            $ctx->defer(
                static function (string $callbackId) use ($claim, $ctx, $catch): void {
                    $claim($ctx, $catch);
                    $ctx->done($callbackId);
                },
            );

            $lastAction = time();
        }
    }
}

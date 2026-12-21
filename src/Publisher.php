<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream;

use Amp\Redis\RedisClient;
use kuaukutsu\poc\queue\stream\internal\Payload;
use kuaukutsu\poc\queue\stream\internal\stream\RedisPublish;
use kuaukutsu\poc\queue\stream\internal\stream\RedisString;
use kuaukutsu\queue\core\exception\QueuePublishException;
use kuaukutsu\queue\core\PublisherInterface;
use kuaukutsu\queue\core\QueueContext;
use kuaukutsu\queue\core\QueueMessage;
use kuaukutsu\queue\core\QueueTask;
use kuaukutsu\queue\core\SchemaInterface;
use Override;
use Throwable;

use function Amp\async;
use function Amp\Future\await;

/**
 * @api
 */
final readonly class Publisher implements PublisherInterface
{
    public function __construct(private RedisClient $redis)
    {
    }

    #[Override]
    public function push(SchemaInterface $schema, QueueTask $task, ?QueueContext $context = null): string
    {
        try {
            $message = QueueMessage::makeMessage($task, $context ?? QueueContext::make($schema));
            $string = new RedisString($this->redis, $schema);
            $stream = new RedisPublish($this->redis, $schema);
            $string->set($task->getUuid(), $message);
        } catch (Throwable $exception) {
            throw new QueuePublishException($schema, $exception);
        }

        try {
            $stream->add(Payload::fromTask($task)->toArray());
        } catch (Throwable $exception) {
            $string->del($task->getUuid());

            throw new QueuePublishException($schema, $exception);
        }

        return $task->getUuid();
    }

    #[Override]
    public function pushBatch(SchemaInterface $schema, iterable $taskBatch, ?QueueContext $context = null): array
    {
        $groupAwait = [];
        foreach ($taskBatch as $task) {
            $groupAwait[] = async($this->push(...), $schema, $task, $context);
        }

        /**
         * @var list<non-empty-string>
         */
        return await($groupAwait);
    }
}

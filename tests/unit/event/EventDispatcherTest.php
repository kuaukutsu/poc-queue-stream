<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\event;

use kuaukutsu\poc\queue\stream\event\CallbackEvent;
use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventDispatcher;
use kuaukutsu\poc\queue\stream\event\EventInterface;
use kuaukutsu\poc\queue\stream\event\EventSubscriberInterface;
use Override;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(EventDispatcher::class)]
final class EventDispatcherTest
{
    public function deliversToMatchingSubscribersInOrder(): void
    {
        $calls = [];
        $event = new CallbackEvent('cb-1');
        $dispatcher = new EventDispatcher([
            $this->subscriber([
                Event::CallbackDone->name => static function (Event $name, EventInterface $event) use (&$calls): void {
                    $calls[] = [1, $name, $event];
                },
            ]),
            $this->subscriber([
                Event::CallbackDone->name => static function (Event $name, EventInterface $event) use (&$calls): void {
                    $calls[] = [2, $name, $event];
                },
            ]),
            $this->subscriber([
                Event::CallbackDeferred->name => static function (
                    Event $name,
                    EventInterface $event,
                ) use (&$calls): void {
                    $calls[] = [3, $name, $event];
                },
            ]),
        ]);

        $dispatcher->trigger(Event::CallbackDone, $event);

        Assert::same($calls, [[1, Event::CallbackDone, $event], [2, Event::CallbackDone, $event]]);
    }

    public function continuesAfterSubscriberThrows(): void
    {
        $received = [];
        $event = new CallbackEvent('cb-1');
        $dispatcher = new EventDispatcher([
            $this->subscriber([
                Event::CallbackDone->name => static function (): never {
                    throw new RuntimeException();
                },
            ]),
            $this->subscriber([
                Event::CallbackDone->name => static function (
                    Event $name,
                    EventInterface $event,
                ) use (&$received): void {
                    $received[] = $event;
                },
            ]),
        ]);

        $dispatcher->trigger(Event::CallbackDone, $event);

        Assert::same($received, [$event]);
    }

    /**
     * @param array<string, callable(Event, EventInterface): void> $callbacks
     */
    private function subscriber(array $callbacks): EventSubscriberInterface
    {
        return new readonly class ($callbacks) implements EventSubscriberInterface {
            /**
             * @param array<string, callable(Event, EventInterface): void> $callbacks
             */
            public function __construct(private array $callbacks)
            {
            }

            #[Override]
            public function subscriptions(): array
            {
                return $this->callbacks;
            }
        };
    }
}

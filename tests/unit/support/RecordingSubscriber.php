<?php

declare(strict_types=1);

namespace kuaukutsu\poc\queue\stream\tests\unit\support;

use kuaukutsu\poc\queue\stream\event\Event;
use kuaukutsu\poc\queue\stream\event\EventInterface;
use kuaukutsu\poc\queue\stream\event\EventSubscriberInterface;
use Override;

final class RecordingSubscriber implements EventSubscriberInterface
{
    /**
     * @var list<Event>
     */
    private readonly array $names;

    /**
     * @var list<array{Event, EventInterface}>
     */
    private array $events = [];

    public function __construct(Event ...$names)
    {
        $this->names = array_values($names);
    }

    #[Override]
    public function subscriptions(): array
    {
        $subscriptions = [];
        foreach ($this->names as $name) {
            $subscriptions[$name->name] = $this->record(...);
        }

        return $subscriptions;
    }

    /**
     * @return list<array{Event, EventInterface}>
     */
    public function events(): array
    {
        return $this->events;
    }

    private function record(Event $name, EventInterface $event): void
    {
        $this->events[] = [$name, $event];
    }
}

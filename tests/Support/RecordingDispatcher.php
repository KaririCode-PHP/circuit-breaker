<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * PSR-14 dispatcher that records events and can simulate a failing
 * listener for one event class (PSR-14 lets listener errors propagate).
 *
 * Example: `$events->failOn(CircuitOpened::class, new RuntimeException('listener broke'));`
 */
final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public private(set) array $events = [];

    /** @var class-string|null */
    private ?string $failingEvent = null;

    private ?Throwable $failure = null;

    /** @param class-string $eventClass */
    public function failOn(string $eventClass, Throwable $failure): void
    {
        $this->failingEvent = $eventClass;
        $this->failure = $failure;
    }

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        if ($this->failure !== null && $this->failingEvent !== null && $event instanceof $this->failingEvent) {
            throw $this->failure;
        }

        return $event;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function ofType(string $class): array
    {
        return array_values(array_filter($this->events, static fn(object $event): bool => $event instanceof $class));
    }
}

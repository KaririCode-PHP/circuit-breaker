<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Provider;

use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
use KaririCode\CircuitBreaker\Core\SystemClock;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use Override;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Registers CircuitBreakerRegistry as a container singleton, so every
 * component of the application shares one breaker per circuit.
 *
 * Preconditions: collaborators come from the container when bound:
 * StateStore, ClockInterface (PSR-20), EventDispatcherInterface (PSR-14)
 * and LoggerInterface (PSR-3). A missing StateStore falls back to
 * InMemoryStateStore with a warning, never silently: under PHP-FPM that
 * store is per request and the circuit never opens. Bind
 * InMemoryStateStore explicitly to accept it.
 *
 * Thread-safety: register() and boot() run once, while the application
 * boots; the registry itself is built on first resolution.
 *
 * Side effects: register() binds one singleton factory and resolves
 * nothing; boot() does nothing. The first resolution may log the
 * missing-store warning, and an entry of the wrong type fails with 7117.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Contract\StateStore;
 * use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
 * use KaririCode\CircuitBreaker\Core\Storage\InMemoryStateStore;
 * use KaririCode\CircuitBreaker\Provider\CircuitBreakerServiceProvider;
 * use KaririCode\Contract\DI\BindableContainer;
 *
 * $container = new class implements BindableContainer {
 *     private array $entries = [];
 *
 *     public function get(string $id): mixed
 *     {
 *         $entry = $this->entries[$id];
 *
 *         return $entry instanceof Closure ? $entry($this) : $entry;
 *     }
 *
 *     public function has(string $id): bool
 *     {
 *         return isset($this->entries[$id]);
 *     }
 *
 *     public function bind(
 *         string $abstract,
 *         callable|string|null $concrete,
 *         bool $singleton = false,
 *     ): void {
 *         $this->entries[$abstract] = $concrete;
 *     }
 *
 *     public function instance(string $abstract, mixed $value): void
 *     {
 *         $this->entries[$abstract] = $value;
 *     }
 * };
 * $container->instance(StateStore::class, new InMemoryStateStore());
 * (new CircuitBreakerServiceProvider())->register($container);
 *
 * $registry = $container->get(CircuitBreakerRegistry::class);
 * assert($registry->get('payment-api')->name->value === 'payment-api');
 * ```
 *
 * References: kariricode/contract 2.11.0 (DI\ServiceProvider,
 * DI\BindableContainer); Spec V4.3.3 §31.
 *
 * @api
 */
final readonly class CircuitBreakerServiceProvider implements ServiceProvider
{
    public function __construct(
        private CircuitBreakerConfig $defaults = new CircuitBreakerConfig(),
        private int $capacity = CircuitBreakerRegistry::DEFAULT_CAPACITY,
    ) {}

    #[Override]
    public function register(BindableContainer $container): void
    {
        $defaults = $this->defaults;
        $capacity = $this->capacity;

        $container->bind(
            abstract: CircuitBreakerRegistry::class,
            concrete: static fn(BindableContainer $container): CircuitBreakerRegistry => new CircuitBreakerRegistry(
                infrastructure: self::infrastructure($container),
                defaults: $defaults,
                capacity: $capacity,
            ),
            singleton: true,
        );
    }

    /** Nothing to boot: the registry is built lazily, on first resolution. */
    #[Override]
    public function boot(): void {}

    private static function infrastructure(BindableContainer $container): CircuitInfrastructure
    {
        $logger = self::optional($container, LoggerInterface::class) ?? new NullLogger();

        return new CircuitInfrastructure(
            store: self::optional($container, StateStore::class) ?? self::processLocalStore($logger),
            clock: self::optional($container, ClockInterface::class) ?? new SystemClock(),
            events: self::optional($container, EventDispatcherInterface::class),
            logger: $logger,
        );
    }

    private static function processLocalStore(LoggerInterface $logger): StateStore
    {
        $logger->warning(
            'No StateStore bound: circuit state is process-local (InMemoryStateStore). Under PHP-FPM circuits never open; bind RedisStateStore, or bind InMemoryStateStore explicitly to accept process-local state.',
        );

        return new InMemoryStateStore();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T|null
     */
    private static function optional(BindableContainer $container, string $id): ?object
    {
        if (!$container->has($id)) {
            return null;
        }

        $entry = $container->get($id);

        if (!$entry instanceof $id) {
            throw ConfigurationException::invalidBinding($id, get_debug_type($entry));
        }

        return $entry;
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use KaririCode\Contract\DI\BindableContainer;
use LogicException;
use Override;

/**
 * Minimal BindableContainer of kariricode/contract 2.11: instances,
 * factories called with the container, and singletons cached after the
 * first resolution. An unknown id fails with ServiceNotFound (NotFound);
 * class-name bindings are not needed by the provider and are refused.
 *
 * Example: `$container->instance(StateStore::class, new InMemoryStateStore());`
 */
final class ArrayContainer implements BindableContainer
{
    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, array{concrete: callable|string|null, singleton: bool}> */
    private array $bindings = [];

    public private(set) int $factoryCalls = 0;

    #[Override]
    public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
    {
        unset($this->instances[$abstract]);
        $this->bindings[$abstract] = ['concrete' => $concrete, 'singleton' => $singleton];
    }

    #[Override]
    public function instance(string $abstract, mixed $value): void
    {
        $this->instances[$abstract] = $value;
    }

    #[Override]
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->bindings[$id]);
    }

    #[Override]
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        $binding = $this->bindings[$id] ?? throw ServiceNotFound::forId($id);
        $concrete = $binding['concrete'];

        if (!is_callable($concrete)) {
            throw new LogicException('ArrayContainer resolves factory bindings only.');
        }

        ++$this->factoryCalls;
        $value = $concrete($this);

        if ($binding['singleton']) {
            $this->instances[$id] = $value;
        }

        return $value;
    }
}

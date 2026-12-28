<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core;

use Countable;
use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use Override;

/**
 * One breaker per circuit name for the whole application, all sharing one
 * CircuitInfrastructure, so every component that protects a dependency
 * agrees on its state.
 *
 * Preconditions: bounded to 256 circuits by default and 4096 at most. Each
 * name costs process memory, a store key and a metric label series, so a
 * registry fed with request data would be a resource-exhaustion vector;
 * names belong in configuration. Asking for an existing circuit with a
 * different configuration fails (7116) instead of silently handing back a
 * breaker with other trip rules.
 *
 * Thread-safety: mutable by design (it caches breakers) and confined to one
 * process; get() has no suspension point, so fibers cannot interleave
 * inside it. The breakers themselves are immutable.
 *
 * Side effects: get() creates and caches a breaker on first use; nothing
 * touches the state store until a breaker decides.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Core\CircuitBreakerRegistry;
 *
 * $registry = new CircuitBreakerRegistry();
 * $payments = $registry->get('payment-api', new CircuitBreakerConfig(failureThreshold: 3));
 *
 * assert($registry->get('payment-api') === $payments);
 * assert($registry->names() === ['payment-api'] && count($registry) === 1);
 * ```
 *
 * References: SPEC-001 §2; OWASP Top 10:2025 (resource exhaustion through
 * unbounded identifiers); ADR-001.
 *
 * @api
 */
final class CircuitBreakerRegistry implements Countable
{
    public const int DEFAULT_CAPACITY = 256;

    private const int MAX_CAPACITY = 4_096;

    /** @var array<string, CircuitBreaker> */
    private array $breakers = [];

    public function __construct(
        private readonly CircuitInfrastructure $infrastructure = new CircuitInfrastructure(),
        private readonly CircuitBreakerConfig $defaults = new CircuitBreakerConfig(),
        private readonly int $capacity = self::DEFAULT_CAPACITY,
    ) {
        if ($capacity < 1 || $capacity > self::MAX_CAPACITY) {
            throw ConfigurationException::invalidRegistryCapacity(self::MAX_CAPACITY);
        }
    }

    /**
     * Breaker of $name, created on first use with $config or the registry
     * defaults. Omitting $config never conflicts.
     *
     * @throws ConfigurationException 7110 invalid name, 7115 registry full, 7116 conflicting configuration
     */
    public function get(string $name, ?CircuitBreakerConfig $config = null): CircuitBreaker
    {
        $existing = $this->breakers[$name] ?? null;

        if ($existing !== null) {
            return $config === null || $config->equals($existing->config)
                ? $existing
                : throw ConfigurationException::conflictingConfiguration($name);
        }

        $circuit = CircuitName::of($name);

        if (count($this->breakers) >= $this->capacity) {
            throw ConfigurationException::registryCapacityExceeded($this->capacity);
        }

        return $this->breakers[$name] = new CircuitBreaker(
            name: $circuit,
            config: $config ?? $this->defaults,
            infrastructure: $this->infrastructure,
        );
    }

    public function has(string $name): bool
    {
        return isset($this->breakers[$name]);
    }

    /**
     * Circuit names in creation order. Read from the breakers, not the array
     * keys: PHP turns a numeric name such as "123" into an integer key.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_map(
            static fn(CircuitBreaker $breaker): string => $breaker->name->value,
            $this->breakers,
        ));
    }

    #[Override]
    public function count(): int
    {
        return count($this->breakers);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Support;

use KaririCode\Contract\Exception\NotFound;
use RuntimeException;

/**
 * NotFound family of kariricode/contract 2.11, thrown by ArrayContainer for
 * an unknown id, as BindableContainer::get() requires.
 *
 * Example: `throw ServiceNotFound::forId(StateStore::class);`
 */
final class ServiceNotFound extends RuntimeException implements NotFound
{
    public static function forId(string $id): self
    {
        return new self(sprintf('No container entry for %s.', json_encode($id, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
    }
}

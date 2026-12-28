<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\ValueObject;

/**
 * Verdict of one admission attempt: whether the call may run, which
 * snapshot must be persisted, and how long a rejected caller should wait.
 *
 * Preconditions: next is the input snapshot itself when nothing changed,
 * so the breaker skips the write by identity; retryAfterSeconds is null
 * for a granted call and at least 1 for a rejected one.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\CircuitBreaker\ValueObject\Admission;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
 *
 * $open = CircuitSnapshot::open(epoch: 1, openedAt: 1767225600.0);
 * $admission = Admission::rejected($open, retryAfterSeconds: 12);
 *
 * assert(!$admission->isGranted && $admission->retryAfterSeconds === 12);
 * ```
 *
 * References: ADR-002; RFC 9110 §10.2.3 (Retry-After in whole seconds).
 *
 * @api
 */
final readonly class Admission
{
    private function __construct(
        public bool $isGranted,
        public CircuitSnapshot $next,
        public ?int $retryAfterSeconds,
    ) {}

    public static function granted(CircuitSnapshot $next): self
    {
        return new self(isGranted: true, next: $next, retryAfterSeconds: null);
    }

    public static function rejected(CircuitSnapshot $next, int $retryAfterSeconds): self
    {
        return new self(isGranted: false, next: $next, retryAfterSeconds: $retryAfterSeconds);
    }
}

<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Core\Storage;

use KaririCode\CircuitBreaker\Contract\StateStore;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\CircuitBreaker\ValueObject\CircuitName;
use KaririCode\CircuitBreaker\ValueObject\CircuitSnapshot;
use KaririCode\CircuitBreaker\ValueObject\VersionedSnapshot;
use Override;
use Redis;
use RedisException;

/**
 * Circuit state shared by every process and host that reaches one Redis,
 * which is what makes the failure threshold count across PHP-FPM workers.
 *
 * Layout: one hash per circuit, `kariricode:circuit-breaker:{name}`, with
 * field `v` (version, positive integer) and field `d` (SnapshotCodec JSON).
 * The compare-and-set is one Lua script: Redis runs a script atomically, so
 * no command interleaves between the version check and the write, and one
 * key per script satisfies the Redis Cluster same-slot rule.
 *
 * Preconditions: the connection must not use OPT_SERIALIZER (checked at
 * construction, 7123) nor OPT_COMPRESSION, because values travel as raw
 * strings. The TTL lies in [86400, 2592000] seconds (7119), never shorter
 * than the longest recovery timeout, so an Open circuit cannot expire into
 * Closed while it is still open.
 *
 * Thread-safety: one phpredis connection serves one request at a time.
 * Processes and hosts share the Redis, not the connection: under coroutine
 * runtimes (Swoole, RoadRunner) give each coroutine its own connection and
 * store, or take one from a pool per call (Spec V4.3.3 §12, E-029).
 *
 * Side effects: load() reads one hash (HMGET). compareAndSet() runs one
 * script that, when the version matches, writes the hash and refreshes its
 * TTL. The script goes out with EVALSHA and again with EVAL when the server
 * answers NOSCRIPT (cache emptied by a restart, a failover or SCRIPT FLUSH),
 * which also caches it on the server.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs ext-redis and a running Redis server
 * use KaririCode\CircuitBreaker\Configuration\CircuitBreakerConfig;
 * use KaririCode\CircuitBreaker\Configuration\CircuitInfrastructure;
 * use KaririCode\CircuitBreaker\Core\CircuitBreaker;
 * use KaririCode\CircuitBreaker\Core\Storage\RedisStateStore;
 * use KaririCode\CircuitBreaker\ValueObject\CircuitName;
 *
 * $redis = new \Redis();
 * $redis->connect('127.0.0.1', 6379);
 *
 * $infrastructure = new CircuitInfrastructure(store: new RedisStateStore($redis));
 * $breaker = new CircuitBreaker(
 *     CircuitName::of('payment-api'),
 *     new CircuitBreakerConfig(),
 *     $infrastructure,
 * );
 * $breaker->execute(fn (): string => 'receipt-17');
 * ```
 *
 * References: Redis documentation, "Scripting with Lua" (atomicity, script
 * cache, NOSCRIPT) and "EXPIRE"; ADR-001; SPEC-001 §4.
 *
 * @api
 */
final readonly class RedisStateStore implements StateStore
{
    public const int DEFAULT_TTL_SECONDS = 86_400;

    private const int MIN_TTL_SECONDS = 86_400;

    private const int MAX_TTL_SECONDS = 2_592_000;

    private const string KEY_PREFIX = 'kariricode:circuit-breaker:';

    private const string VERSION_FIELD = 'v';

    private const string DATA_FIELD = 'd';

    private const string VERSION_PATTERN = '/^[1-9][0-9]{0,17}\z/';

    /** KEYS[1] circuit hash; ARGV[1] expected version, ARGV[2] snapshot JSON, ARGV[3] TTL seconds. */
    private const string COMPARE_AND_SET = <<<'LUA'
        local current = tonumber(redis.call('HGET', KEYS[1], 'v') or '0')
        if current ~= tonumber(ARGV[1]) then
            return 0
        end
        redis.call('HSET', KEYS[1], 'v', current + 1, 'd', ARGV[2])
        redis.call('EXPIRE', KEYS[1], ARGV[3])
        return 1
        LUA;

    private string $scriptSha;

    public function __construct(
        private Redis $redis,
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private SnapshotCodec $codec = new SnapshotCodec(),
    ) {
        if ($ttlSeconds < self::MIN_TTL_SECONDS || $ttlSeconds > self::MAX_TTL_SECONDS) {
            throw ConfigurationException::invalidStoreTtl(self::MIN_TTL_SECONDS, self::MAX_TTL_SECONDS);
        }

        if (self::serializes($redis->getOption(Redis::OPT_SERIALIZER))) {
            throw StateStoreException::serializingConnection();
        }

        $this->scriptSha = sha1(self::COMPARE_AND_SET);
    }

    #[Override]
    public function load(CircuitName $name): VersionedSnapshot
    {
        try {
            $fields = $this->redis->hMGet($this->key($name), [self::VERSION_FIELD, self::DATA_FIELD]);
        } catch (RedisException $error) {
            throw StateStoreException::unavailable(circuit: $name->value, operation: 'load', previous: $error);
        }

        if (!is_array($fields)) {
            throw StateStoreException::unexpectedReplyTo('HMGET', $this->lastError());
        }

        return $this->versioned(
            name: $name,
            version: $fields[self::VERSION_FIELD] ?? false,
            payload: $fields[self::DATA_FIELD] ?? false,
        );
    }

    #[Override]
    public function compareAndSet(CircuitName $name, int $expectedVersion, CircuitSnapshot $next): bool
    {
        $arguments = [$this->key($name), (string) $expectedVersion, $this->codec->encode($next), (string) $this->ttlSeconds];

        try {
            $written = $this->runCompareAndSet($arguments);
        } catch (RedisException $error) {
            throw StateStoreException::unavailable(circuit: $name->value, operation: 'compare-and-set', previous: $error);
        }

        return $written ?? throw StateStoreException::unexpectedReplyTo('compare-and-set', $this->lastError());
    }

    /**
     * True when written, false when the version moved, null for any other
     * reply. ext-redis calls keep positional arguments: the package supports
     * every phpredis 6.x, and positional calls do not depend on its
     * parameter names.
     *
     * @param list<string> $arguments
     *
     * @throws RedisException
     */
    private function runCompareAndSet(array $arguments): ?bool
    {
        $this->redis->clearLastError();
        $written = self::written($this->redis->evalSha($this->scriptSha, $arguments, 1));

        if ($written === null && str_starts_with($this->redis->getLastError() ?? '', 'NOSCRIPT')) {
            $this->redis->clearLastError();
            $written = self::written($this->redis->eval(self::COMPARE_AND_SET, $arguments, 1));
        }

        return $written;
    }

    private function versioned(CircuitName $name, mixed $version, mixed $payload): VersionedSnapshot
    {
        if ($version === false && $payload === false) {
            return new VersionedSnapshot(CircuitSnapshot::initial(), 0);
        }

        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1 || !is_string($payload)) {
            throw StateStoreException::snapshotVersionMalformed($name->value);
        }

        return new VersionedSnapshot($this->codec->decode($payload, $name), (int) $version);
    }

    private static function written(mixed $reply): ?bool
    {
        return match ($reply) {
            1 => true,
            0 => false,
            default => null,
        };
    }

    private static function serializes(mixed $serializer): bool
    {
        return $serializer !== false && $serializer !== Redis::SERIALIZER_NONE;
    }

    private function key(CircuitName $name): string
    {
        return self::KEY_PREFIX . $name->value;
    }

    private function lastError(): string
    {
        return $this->redis->getLastError() ?? 'no error reported by the server';
    }
}

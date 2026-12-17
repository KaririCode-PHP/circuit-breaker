<?php

declare(strict_types=1);

namespace KaririCode\CircuitBreaker\Tests\Unit\Exception;

use Closure;
use KaririCode\CircuitBreaker\Exception\CbCode;
use KaririCode\CircuitBreaker\Exception\CircuitOpenException;
use KaririCode\CircuitBreaker\Exception\ConfigurationException;
use KaririCode\CircuitBreaker\Exception\PermitException;
use KaririCode\CircuitBreaker\Exception\StateStoreException;
use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Contract\Exception\NotFound;
use KaririCode\Contract\Exception\Protocol;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Contract\Exception\Validation;
use KaririCode\Contract\Resilience\CallNotPermittedException;
use KaririCode\Exception\ConfigurationException as KaririConfigurationException;
use KaririCode\Exception\RuntimeException as KaririRuntimeException;
use KaririCode\Exception\ValidationException as KaririValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every exception of the package belongs to exactly one family of
 * kariricode/contract, through the kariricode/exception bases, carries a
 * CbCode from 7100–7199 and starts its message with that code; identifiers
 * are quoted so a log line cannot be forged, the store's reply stays out of
 * the text, and what a handler reads is typed data (Specification 4.8.1 §8.4,
 * errata E-047; ADR-008).
 */
#[CoversClass(CbCode::class)]
#[CoversClass(CircuitOpenException::class)]
#[CoversClass(ConfigurationException::class)]
#[CoversClass(StateStoreException::class)]
#[CoversClass(PermitException::class)]
final class ExceptionFamiliesTest extends TestCase
{
    private const array FAMILIES = [Validation::class, NotFound::class, Configuration::class, Protocol::class, ContainerFailure::class, Runtime::class];

    /**
     * Factories run inside the test, not in the provider, so their code is
     * measured by coverage and by mutation testing.
     *
     * @return iterable<string, array{int, Closure(): \Throwable, class-string}>
     */
    public static function exceptions(): iterable
    {
        $cause = new RuntimeException('connection refused');

        yield 'circuitOpen' => [7100, static fn(): \Throwable => CircuitOpenException::circuitOpen('payment-api', 30), Runtime::class];
        yield 'trialsExhausted' => [7101, static fn(): \Throwable => CircuitOpenException::trialsExhausted('payment-api', 12), Runtime::class];
        yield 'stateUnavailable' => [7102, static fn(): \Throwable => CircuitOpenException::stateUnavailable('payment-api', $cause), Runtime::class];
        yield 'invalidCircuitName' => [7110, static fn(): \Throwable => ConfigurationException::invalidCircuitName(), Configuration::class];
        yield 'invalidFailureThreshold' => [7111, static fn(): \Throwable => ConfigurationException::invalidFailureThreshold(), Configuration::class];
        yield 'invalidRecoveryTimeout' => [7112, static fn(): \Throwable => ConfigurationException::invalidRecoveryTimeout(), Configuration::class];
        yield 'invalidHalfOpenMaxAttempts' => [7113, static fn(): \Throwable => ConfigurationException::invalidHalfOpenMaxAttempts(), Configuration::class];
        yield 'invalidIgnoredException' => [7114, static fn(): \Throwable => ConfigurationException::invalidIgnoredException(2), Configuration::class];
        yield 'registryCapacityExceeded' => [7115, static fn(): \Throwable => ConfigurationException::registryCapacityExceeded(256), Configuration::class];
        yield 'conflictingConfiguration' => [7116, static fn(): \Throwable => ConfigurationException::conflictingConfiguration('payment-api'), Configuration::class];
        yield 'invalidBinding' => [7117, static fn(): \Throwable => ConfigurationException::invalidBinding('Psr\Log\LoggerInterface', 'stdClass'), Configuration::class];
        yield 'invalidRegistryCapacity' => [7118, static fn(): \Throwable => ConfigurationException::invalidRegistryCapacity(4096), Configuration::class];
        yield 'invalidStoreTtl' => [7119, static fn(): \Throwable => ConfigurationException::invalidStoreTtl(86_400, 2_592_000), Configuration::class];
        yield 'unavailable' => [7120, static fn(): \Throwable => StateStoreException::unavailable('payment-api', 'load', $cause), Runtime::class];
        yield 'snapshotNotJson' => [7121, static fn(): \Throwable => StateStoreException::snapshotNotJson('payment-api', $cause), Runtime::class];
        yield 'snapshotFormatUnsupported' => [7121, static fn(): \Throwable => StateStoreException::snapshotFormatUnsupported('payment-api'), Runtime::class];
        yield 'snapshotStateUnknown' => [7121, static fn(): \Throwable => StateStoreException::snapshotStateUnknown('payment-api'), Runtime::class];
        yield 'snapshotCounterInvalid' => [7121, static fn(): \Throwable => StateStoreException::snapshotCounterInvalid('payment-api', 'e'), Runtime::class];
        yield 'snapshotTimestampInvalid' => [7121, static fn(): \Throwable => StateStoreException::snapshotTimestampInvalid('payment-api'), Runtime::class];
        yield 'snapshotContradictory' => [7121, static fn(): \Throwable => StateStoreException::snapshotContradictory('payment-api'), Runtime::class];
        yield 'snapshotVersionMalformed' => [7121, static fn(): \Throwable => StateStoreException::snapshotVersionMalformed('payment-api'), Runtime::class];
        yield 'corruptedSnapshot (deprecated)' => [7121, static fn(): \Throwable => StateStoreException::corruptedSnapshot('payment-api', 'unknown state'), Runtime::class];
        yield 'contentionExceeded' => [7122, static fn(): \Throwable => StateStoreException::contentionExceeded('payment-api', 16), Runtime::class];
        yield 'unexpectedReplyTo' => [7123, static fn(): \Throwable => StateStoreException::unexpectedReplyTo('HMGET', 'WRONGTYPE'), Runtime::class];
        yield 'serializingConnection' => [7123, static fn(): \Throwable => StateStoreException::serializingConnection(), Runtime::class];
        yield 'unexpectedReply (deprecated)' => [7123, static fn(): \Throwable => StateStoreException::unexpectedReply('HMGET', 'WRONGTYPE'), Runtime::class];
        yield 'foreignPermit' => [7130, static fn(): \Throwable => PermitException::foreignPermit('payment-api'), Validation::class];
        yield 'alreadySettled' => [7131, static fn(): \Throwable => PermitException::alreadySettled('payment-api'), Validation::class];
    }

    /** @param Closure(): \Throwable $make */
    #[Test]
    #[DataProvider('exceptions')]
    public function belongsToExactlyOneContractFamily(int $code, Closure $make, string $family): void
    {
        $error = $make();
        $families = array_values(array_filter(self::FAMILIES, static fn(string $candidate): bool => $error instanceof $candidate));

        self::assertSame($code, $error->getCode());
        $errorCode = match (true) {
            $error instanceof KaririRuntimeException, $error instanceof KaririConfigurationException, $error instanceof KaririValidationException => $error->errorCode,
            default => null,
        };
        self::assertSame(CbCode::from($code), $errorCode, 'the CbCode case travels with the exception');
        self::assertSame([$family], $families);
        self::assertInstanceOf(ExceptionInterface::class, $error);
    }

    /** @param Closure(): \Throwable $make */
    #[Test]
    #[DataProvider('exceptions')]
    public function messageStartsWithItsCodeAndStaysOnOneLine(int $code, Closure $make): void
    {
        $message = $make()->getMessage();

        self::assertStringStartsWith(sprintf('[CB_%d] ', $code), $message);
        self::assertStringNotContainsString("\n", $message);
    }

    #[Test]
    public function everyCodeSitsInTheBlockRegisteredForThePrefix(): void
    {
        $block = CbCode::block();

        self::assertSame('CB', CbCode::prefix());
        self::assertSame([7100, 7199], [$block->first, $block->last]);

        foreach (CbCode::cases() as $case) {
            self::assertTrue($block->contains($case->value), $case->name);
        }
    }

    #[Test]
    public function rejectionsAreTheContractsCallNotPermittedException(): void
    {
        $cause = new RuntimeException('connection refused');
        $open = CircuitOpenException::circuitOpen('payment-api', 30);
        $exhausted = CircuitOpenException::trialsExhausted('payment-api', 12);
        $unknown = CircuitOpenException::stateUnavailable('payment-api', $cause);

        self::assertInstanceOf(CallNotPermittedException::class, $open);
        self::assertSame('payment-api', $open->circuit);
        self::assertSame(30, $open->retryAfterSeconds);
        self::assertStringEndsWith('call rejected; retry in 30 s.', $open->getMessage());
        self::assertStringEndsWith('call rejected; retry in 12 s.', $exhausted->getMessage());
        self::assertNull($unknown->retryAfterSeconds);
        self::assertSame($cause, $unknown->getPrevious());
        self::assertStringEndsWith('call rejected.', CircuitOpenException::circuitOpen('payment-api', null)->getMessage());
    }

    #[Test]
    public function identifiersAreQuotedSoALogLineCannotBeForged(): void
    {
        $forged = StateStoreException::unexpectedReply('HMGET', "WRONGTYPE\n[CB_7100] forged entry");
        $invalidUtf8 = PermitException::alreadySettled("api\xff");

        self::assertStringContainsString('"WRONGTYPE\n[CB_7100] forged entry"', $forged->getMessage());
        self::assertStringNotContainsString("\n", $forged->getMessage());
        self::assertStringContainsString("\"api\u{FFFD}\"", $invalidUtf8->getMessage());
        self::assertSame("api\xff", $invalidUtf8->circuit);
    }

    #[Test]
    public function theStoresReplyIsDataNotText(): void
    {
        $unexpected = StateStoreException::unexpectedReplyTo('HMGET', "WRONGTYPE\n[CB_7100] forged entry");
        $serializing = StateStoreException::serializingConnection();

        self::assertSame('[CB_7123] State store gave an unexpected reply to HMGET.', $unexpected->getMessage());
        self::assertSame(['HMGET', "WRONGTYPE\n[CB_7100] forged entry"], [$unexpected->operation, $unexpected->reply]);
        self::assertSame('[CB_7123] Redis connection serializes values; set OPT_SERIALIZER to SERIALIZER_NONE.', $serializing->getMessage());
        self::assertSame(['connection setup', null], [$serializing->operation, $serializing->reply]);
    }

    #[Test]
    public function eachCorruptedSnapshotStatesTheRuleItBreaks(): void
    {
        self::assertSame(
            [
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (not a flat JSON object); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (unsupported format); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (unknown state); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (field "e" is not a non-negative integer); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (field "t" is not a non-negative timestamp); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (fields contradict the state); inspect or delete the entry.',
                '[CB_7121] Stored state of circuit "payment-api" is corrupted (missing or malformed version field); inspect or delete the entry.',
            ],
            array_map(
                static fn(StateStoreException $error): string => $error->getMessage(),
                [
                    StateStoreException::snapshotNotJson('payment-api'),
                    StateStoreException::snapshotFormatUnsupported('payment-api'),
                    StateStoreException::snapshotStateUnknown('payment-api'),
                    StateStoreException::snapshotCounterInvalid('payment-api', 'e'),
                    StateStoreException::snapshotTimestampInvalid('payment-api'),
                    StateStoreException::snapshotContradictory('payment-api'),
                    StateStoreException::snapshotVersionMalformed('payment-api'),
                ],
            ),
        );
        self::assertSame(['payment-api', 'e'], [StateStoreException::snapshotCounterInvalid('payment-api', 'e')->circuit, StateStoreException::snapshotCounterInvalid('payment-api', 'e')->field]);
        self::assertSame('t', StateStoreException::snapshotTimestampInvalid('payment-api')->field);
        self::assertSame('payment-api', StateStoreException::corruptedSnapshot('payment-api', 'unknown state')->circuit);
    }

    #[Test]
    public function messagesStateTheRuleWithoutTheRejectedValue(): void
    {
        self::assertSame(
            '[CB_7114] Ignored exception at position 2 is not the name of a Throwable class.',
            ConfigurationException::invalidIgnoredException(2)->getMessage(),
        );
        self::assertSame(
            '[CB_7119] State store TTL must be between 86400 and 2592000 seconds; a shorter TTL would let an Open circuit expire into Closed.',
            ConfigurationException::invalidStoreTtl(86_400, 2_592_000)->getMessage(),
        );
        self::assertStringContainsString('(256 circuits)', ConfigurationException::registryCapacityExceeded(256)->getMessage());
        self::assertStringContainsString('between 1 and 4096', ConfigurationException::invalidRegistryCapacity(4096)->getMessage());
        self::assertStringContainsString('got stdClass', ConfigurationException::invalidBinding('Psr\Log\LoggerInterface', 'stdClass')->getMessage());
        self::assertStringContainsString('lost 16 consecutive', StateStoreException::contentionExceeded('payment-api', 16)->getMessage());
        self::assertStringContainsString('during load of circuit "payment-api"', StateStoreException::unavailable('payment-api', 'load')->getMessage());
    }

    #[Test]
    public function whatAHandlerReadsIsTypedData(): void
    {
        $ttl = ConfigurationException::invalidStoreTtl(86_400, 2_592_000);
        $capacity = ConfigurationException::invalidRegistryCapacity(4096);
        $binding = ConfigurationException::invalidBinding('Psr\Log\LoggerInterface', 'stdClass');
        $contention = StateStoreException::contentionExceeded('payment-api', 16);
        $unavailable = StateStoreException::unavailable('payment-api', 'load');

        self::assertSame(2, ConfigurationException::invalidIgnoredException(2)->position);
        self::assertSame(256, ConfigurationException::registryCapacityExceeded(256)->capacity);
        self::assertSame('payment-api', ConfigurationException::conflictingConfiguration('payment-api')->circuit);
        self::assertSame(['Psr\Log\LoggerInterface', 'stdClass'], [$binding->entryId, $binding->actualType]);
        self::assertSame([1, 4096], [$capacity->minimum, $capacity->maximum]);
        self::assertSame([86_400, 2_592_000], [$ttl->minimum, $ttl->maximum]);
        self::assertSame(['payment-api', 16], [$contention->circuit, $contention->attempts]);
        self::assertSame(['payment-api', 'load'], [$unavailable->circuit, $unavailable->operation]);
        self::assertSame('payment-api', PermitException::foreignPermit('payment-api')->circuit);
        self::assertNull(ConfigurationException::invalidCircuitName()->circuit, 'a rejected name is never data either (E-047)');
    }
}

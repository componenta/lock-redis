<?php

declare(strict_types=1);

use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;
use Componenta\Redis\Transport\PredisExecutor;

/**
 * Run the real managers on independent connections to a disposable primary.
 *
 * @param Closure(array<string, RedisLeaseManager>, Closure(?LeaseInterface): LeaseInterface): void $exercise
 */
function withSharedLeaseTransports(Closure $exercise): void
{
    $port = getenv('LOCK_REDIS_TEST_PORT');
    if (!is_string($port) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('Set LOCK_REDIS_TEST_PORT to an isolated loopback Redis instance.');
    }
    if (!extension_loaded('redis')) {
        throw new RuntimeException('The transport interoperability fixture requires phpredis.');
    }

    $native = new Redis();
    $predis = null;
    $leases = [];

    try {
        if (!$native->connect('127.0.0.1', (int) $port, 1.0, null, 0, 1.0)
            || !$native->setOption(Redis::OPT_MAX_RETRIES, 0)) {
            throw new RuntimeException('Cannot configure the isolated native Redis connection.');
        }
        $predis = new PredisExecutor([
            'host' => '127.0.0.1',
            'port' => (int) $port,
            'timeout' => 1.0,
            'read_write_timeout' => 1.0,
        ]);
        $namespace = 'interop-' . bin2hex(random_bytes(12));
        $managers = [
            'predis' => new RedisLeaseManager(new RedisScriptExecutor($predis), $namespace),
            'native' => new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($native)), $namespace),
        ];
        $granted = static function (?LeaseInterface $lease) use (&$leases): LeaseInterface {
            if ($lease === null) {
                throw new RuntimeException('An uncontended lease was not granted.');
            }
            $leases[] = $lease;

            return $lease;
        };

        $exercise($managers, $granted);
    } finally {
        foreach ($leases as $lease) {
            try {
                $lease->release();
            } catch (LockException) {
                // Every fixture lease has a bounded TTL on the disposable server.
            }
        }
        try {
            $predis?->close();
        } finally {
            if ($native->isConnected()) {
                $native->close();
            }
        }
    }
}

test('Predis and native transports agree on exclusive ownership and renewal', function (bool $nativeFirst): void {
    withSharedLeaseTransports(function (array $managers, Closure $granted) use ($nativeFirst): void {
        [$first, $second] = $nativeFirst
            ? [$managers['native'], $managers['predis']]
            : [$managers['predis'], $managers['native']];

        $lease = $granted($first->tryAcquireLease('exclusive', 30_000));
        expect($second->tryAcquireLease('exclusive', 30_000))->toBeNull()
            ->and($second->tryAcquireLease('exclusive', 30_000, LockMode::Shared))->toBeNull()
            ->and($lease->isHeld())->toBeTrue()
            ->and($lease->renew(30_000))->toBeTrue()
            ->and($lease->release())->toBeTrue();

        $successor = $granted($second->tryAcquireLease('exclusive', 30_000));
        expect($lease->release())->toBeFalse()
            ->and($successor->isHeld())->toBeTrue()
            ->and($successor->release())->toBeTrue();
    });
})->with(['Predis acquires first' => [false], 'native acquires first' => [true]]);

test('shared readers from different transports jointly exclude a writer', function (bool $nativeFirst): void {
    withSharedLeaseTransports(function (array $managers, Closure $granted) use ($nativeFirst): void {
        [$first, $second] = $nativeFirst
            ? [$managers['native'], $managers['predis']]
            : [$managers['predis'], $managers['native']];

        $reader = $granted($first->tryAcquireLease('shared', 30_000, LockMode::Shared));
        $other = $granted($second->tryAcquireLease('shared', 30_000, LockMode::Shared));

        expect($first->tryAcquireLease('shared', 30_000))->toBeNull()
            ->and($second->tryAcquireLease('shared', 30_000))->toBeNull()
            ->and($reader->release())->toBeTrue()
            ->and($other->isHeld())->toBeTrue()
            ->and($first->tryAcquireLease('shared', 30_000))->toBeNull()
            ->and($other->release())->toBeTrue();

        $writer = $granted($first->tryAcquireLease('shared', 30_000));
        expect($other->release())->toBeFalse()
            ->and($writer->isHeld())->toBeTrue()
            ->and($writer->release())->toBeTrue();
    });
})->with(['Predis acquires first' => [false], 'native acquires first' => [true]]);

test('both transports preserve distinct textual and binary lease keys', function (bool $nativeFirst): void {
    withSharedLeaseTransports(function (array $managers, Closure $granted) use ($nativeFirst): void {
        [$first, $second] = $nativeFirst
            ? [$managers['native'], $managers['predis']]
            : [$managers['predis'], $managers['native']];

        $leases = [];
        foreach (['01', '1', "\xff"] as $key) {
            $leases[] = $granted($first->tryAcquireLease($key, 30_000));
            expect($second->tryAcquireLease($key, 30_000))->toBeNull();
        }
        foreach ($leases as $lease) {
            expect($lease->isHeld())->toBeTrue()
                ->and($lease->release())->toBeTrue();
        }
    });
})->with(['Predis acquires first' => [false], 'native acquires first' => [true]]);

test('an expired lease cannot mutate a successor acquired through the other transport', function (
    bool $nativeFirst,
    string $operation,
): void {
    withSharedLeaseTransports(function (array $managers, Closure $granted) use ($nativeFirst, $operation): void {
        [$first, $second] = $nativeFirst
            ? [$managers['native'], $managers['predis']]
            : [$managers['predis'], $managers['native']];

        $expired = $granted($first->tryAcquireLease('expiry', 100));
        $successor = $granted((new LockWaiter(1))->acquireLeaseWithin($second, 'expiry', 30_000, 5_000));

        // The stale operation reaches Redis before any local held-state check.
        $result = $operation === 'renew' ? $expired->renew(30_000) : $expired->release();
        expect($result)->toBeFalse()
            ->and($successor->isHeld())->toBeTrue()
            ->and($successor->release())->toBeTrue();
    });
})->with(['Predis expires first' => [false], 'native expires first' => [true]])
    ->with(['renew', 'release']);

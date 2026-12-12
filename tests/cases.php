<?php

declare(strict_types=1);

use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Lock\CapacityException;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\LockMode;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;
use Componenta\Redis\Exception\RedisIndeterminateException;
use Componenta\Redis\Exception\RedisNotExecutedException;

require_once __DIR__ . '/ReplyExecutor.php';

return [
    'confirmed acquisition returns a lease for the exact key and mode' => static function (Closure $same): void {
        $executor = new class implements RedisScriptExecutorInterface {
            public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): string|int|array|null
            {
                return 1;
            }
        };
        $manager = new RedisLeaseManager($executor);
        $lease = $manager->tryAcquireLease('order:42', 100, LockMode::Shared);
        $same(true, $lease instanceof LeaseInterface);
        $same('order:42', $lease->key);
        $same(LockMode::Shared, $lease->mode);
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(false, $lease->isHeld());
        $same(false, $lease->release());
    },
    'confirmed contention and capacity are distinct outcomes' => static function (Closure $same): void {
        $executor = new ReplyExecutor([0, 2, 1]);
        $manager = new RedisLeaseManager($executor);
        $same(null, $manager->tryAcquireLease('key', 100));
        $same(CapacityException::class, caught(static fn () => $manager->tryAcquireLease('key', 100))::class);
        $same(true, $manager->tryAcquireLease('key', 100) instanceof LeaseInterface);
        $same(3, count($executor->calls));
    },
    'invalid keys namespaces and TTLs are rejected before dispatch' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1]);
        foreach (['', 'a:b', 'a b', str_repeat('x', 65)] as $namespace) {
            $same(InvalidArgumentException::class, caught(static fn () => new RedisLeaseManager($executor, $namespace))::class);
        }
        $manager = new RedisLeaseManager($executor);
        foreach (['', "x\0y", "x\n", "\x7f", str_repeat('x', 513)] as $key) {
            $same(InvalidArgumentException::class, caught(static fn () => $manager->tryAcquireLease($key, 1))::class);
        }
        foreach ([0, -1, 604_800_001, PHP_INT_MAX] as $ttl) {
            $same(InvalidArgumentException::class, caught(static fn () => $manager->tryAcquireLease('key', $ttl))::class);
        }
        $same([], $executor->calls);
        $lease = $manager->tryAcquireLease(str_repeat('x', 512), 604_800_000);
        $same(true, $lease instanceof LeaseInterface);
        $same(InvalidArgumentException::class, caught(static fn () => $lease->renew(0))::class);
        $same(1, count($executor->calls));
    },
    'wire keys preserve binary identity and each acquisition has a fresh owner' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 1, 1, 1, 1, 1]);
        $manager = new RedisLeaseManager($executor, 'tenant');
        $a = $manager->tryAcquireLease('01', 15, LockMode::Shared);
        $b = $manager->tryAcquireLease('01', 15, LockMode::Shared);
        $manager->tryAcquireLease('1', 15);
        $manager->tryAcquireLease("\xff", 15);
        (new RedisLeaseManager($executor, 'other'))->tryAcquireLease('01', 15);
        $same(true, $a->renew(3));
        [$first, $second, $third, $fourth, $fifth, $renewal] = $executor->calls;
        $same('componenta:lock:v1:tenant:3031', $first['key']);
        $same($first['key'], $second['key']);
        $same('componenta:lock:v1:tenant:31', $third['key']);
        $same('componenta:lock:v1:tenant:ff', $fourth['key']);
        $same('componenta:lock:v1:other:3031', $fifth['key']);
        $same(1, preg_match('/^s:[0-9a-f]{64}$/D', $first['arguments'][1]));
        $same(1, preg_match('/^x:[0-9a-f]{64}$/D', $third['arguments'][1]));
        $same(false, $first['arguments'][1] === $second['arguments'][1]);
        $same(['renew', $first['arguments'][1], '3'], $renewal['arguments']);
        $same(true, $renewal['mutating']);
        $same('01', $b->key);
    },
    'confirmed loss is terminal and does not send stale mutations' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 0, 1, 0, 1, 0]);
        $manager = new RedisLeaseManager($executor);
        foreach (['isHeld', 'release', 'renew'] as $method) {
            $lease = $manager->tryAcquireLease('key', 10);
            $same(false, $method === 'renew' ? $lease->renew(20) : $lease->$method());
            $same(false, $lease->isHeld());
            $same(false, $lease->release());
            $same(false, $lease->renew(20));
        }
        $same(6, count($executor->calls));
        $same(false, $executor->calls[1]['mutating']);
    },
    'invalid or missing mutation responses are indeterminate rather than contention' => static function (Closure $same): void {
        foreach ([false, true, null, '0', 0.0, [], 4, new RuntimeException('network')] as $reply) {
            $executor = new ReplyExecutor([$reply]);
            $manager = new RedisLeaseManager($executor);
            $same(IndeterminateLockException::class, caught(static fn () => $manager->tryAcquireLease('key', 10))::class);
            $same(1, count($executor->calls));
        }
        $executor = new ReplyExecutor([3]);
        $same(LockException::class, caught(static fn () => (new RedisLeaseManager($executor))->tryAcquireLease('key', 10))::class);
    },
    'unconfirmed release or renewal permanently poisons only that handle' => static function (Closure $same): void {
        foreach (['release', 'renew'] as $operation) {
            $failure = new RedisIndeterminateException('Lost reply.');
            $executor = new ReplyExecutor([1, $failure, 1, 1]);
            $manager = new RedisLeaseManager($executor);
            $lease = $manager->tryAcquireLease('key', 10);
            $domainFailure = caught(static fn () => $operation === 'renew' ? $lease->renew(20) : $lease->release());
            $same(IndeterminateLockException::class, $domainFailure::class);
            $same($failure, $domainFailure->getPrevious());
            foreach ([$lease->release(...), $lease->isHeld(...), static fn () => $lease->renew(10)] as $attempt) {
                $error = caught($attempt);
                $same(IndeterminateLockException::class, $error::class);
                $same($domainFailure, $error->getPrevious());
            }
            $same(2, count($executor->calls));
            $next = $manager->tryAcquireLease('other', 100);
            $same(true, $next->release());
        }
    },
    'confirmed nonexecution and read failure do not poison a handle' => static function (Closure $same): void {
        foreach ([new RedisNotExecutedException('Not sent.'), new InvalidArgumentException('Operation configuration rejected before dispatch.')] as $failure) {
            $executor = new ReplyExecutor([1, $failure, false, 1, 1, 1]);
            $lease = (new RedisLeaseManager($executor))->tryAcquireLease('key', 10);
            $domainFailure = caught(static fn () => $lease->renew(20));
            $same(LockException::class, $domainFailure::class);
            $same($failure, $domainFailure->getPrevious());
            $same(LockException::class, caught($lease->isHeld(...))::class);
            $same(true, $lease->isHeld());
            $same(true, $lease->renew(20));
            $same(true, $lease->release());
            $same(6, count($executor->calls));
        }
    },
    'bounded waiting only retries confirmed contention' => static function (Closure $same): void {
        $clock = new ManualMonotonicClock();
        $waiter = new LockWaiter(1, $clock, new ManualSleeper($clock));
        $error = new RedisIndeterminateException('Lost reply.');
        $executor = new ReplyExecutor([0, 0, $error]);
        $manager = new RedisLeaseManager($executor);
        $domainFailure = caught(static fn () => $waiter->acquireLeaseWithin($manager, 'key', 100, 10));
        $same(IndeterminateLockException::class, $domainFailure::class);
        $same($error, $domainFailure->getPrevious());
        $same(2_000_000, $clock->nowNanoseconds());
        $same(3, count($executor->calls));
        foreach ($executor->calls as $call) {
            $same('100', $call['arguments'][2]);
        }
    },
    'ownership and manager cannot be cloned or serialized' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 1]);
        $manager = new RedisLeaseManager($executor);
        $lease = $manager->tryAcquireLease('key', 100);
        foreach ([$manager, $lease] as $object) {
            $same(LogicException::class, caught(static fn () => clone $object)::class);
            $same(LogicException::class, caught(static fn () => serialize($object))::class);
        }
        $same(true, $lease->isHeld());
    },
    ...require __DIR__ . '/permission-contract.php',
    ...require __DIR__ . '/ownership-contract.php',
    ...require __DIR__ . '/mutation-contract.php',
];

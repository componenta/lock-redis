<?php

declare(strict_types=1);

namespace Componenta\Lock\Redis;

use Componenta\Lock\CapacityException;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LeaseManagerInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\LockMode;
use Componenta\Lock\Redis\Internal\RedisLease;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Renewable leases on one authoritative Redis primary. */
final class RedisLeaseManager implements LeaseManagerInterface
{
    public const int MAX_TTL_MILLISECONDS = 604_800_000;
    public const int MAX_SHARED_OWNERS = 1024;

    private readonly string $script;
    private readonly int $pid;
    private bool $busy = false;

    public function __construct(
        private readonly RedisScriptExecutorInterface $executor,
        public readonly string $namespace = 'default',
    ) {
        if (PHP_INT_SIZE !== 8) {
            throw new LockException('Redis leases require 64-bit PHP.');
        }
        if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $namespace) !== 1) {
            throw new InvalidArgumentException('Invalid Redis lease namespace.');
        }
        $pid = getmypid();
        if ($pid === false) {
            throw new LockException('Cannot identify the current process.');
        }
        $this->pid = $pid;
        $script = @file_get_contents(dirname(__DIR__) . '/resources/lease.lua');
        if ($script === false || $script === '') {
            throw new LockException('Cannot load the Redis lease script.');
        }
        $this->script = $script;
    }

    public function tryAcquireLease(string $key, int $ttlMilliseconds, LockMode $mode = LockMode::Exclusive): ?LeaseInterface
    {
        $this->assertProcess();
        if ($key === '' || strlen($key) > 512 || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            throw new InvalidArgumentException('Lock key must contain 1–512 bytes without ASCII control characters.');
        }
        self::validateTtl($ttlMilliseconds);
        $redisKey = 'componenta:lock:v1:' . $this->namespace . ':' . bin2hex($key);
        try {
            $member = ($mode === LockMode::Exclusive ? 'x:' : 's:') . bin2hex(random_bytes(32));
        } catch (Throwable $error) {
            throw new LockException('Cannot generate lease identity.', previous: $error);
        }
        if (!$this->transition('acquire', $redisKey, $member, $ttlMilliseconds)) {
            return null;
        }
        return new RedisLease(
            $key,
            $mode,
            $this->assertProcess(...),
            fn (): bool => $this->transition('held', $redisKey, $member),
            fn (): bool => $this->transition('release', $redisKey, $member),
            fn (int $ttl): bool => $this->transition('renew', $redisKey, $member, $ttl),
        );
    }

    /** @internal */
    public static function validateTtl(int $ttlMilliseconds): void
    {
        if ($ttlMilliseconds < 1 || $ttlMilliseconds > self::MAX_TTL_MILLISECONDS) {
            throw new InvalidArgumentException('Lease TTL must be between 1 and 604800000 milliseconds.');
        }
    }

    private function assertProcess(): void
    {
        if (getmypid() !== $this->pid) {
            throw new LockException('Redis lease manager cannot be used after a fork.');
        }
    }

    private function transition(string $operation, string $key, string $member, int $ttl = 0): bool
    {
        $this->assertProcess();
        if ($this->busy) {
            throw new LockException('Reentrant or overlapping Redis lease operation.');
        }
        $mutating = $operation !== 'held';
        $this->busy = true;
        try {
            try {
                $reply = $this->executor->execute($this->script, $key, [$operation, $member, (string) $ttl], $mutating);
            } catch (LockException $error) {
                throw $error;
            } catch (Throwable $error) {
                throw $mutating
                    ? new IndeterminateLockException('Redis mutation outcome is unknown.', previous: $error)
                    : new LockException('Cannot inspect Redis lease.', previous: $error);
            }
            if (getmypid() !== $this->pid) {
                throw $mutating
                    ? new IndeterminateLockException('Process changed during Redis mutation.')
                    : new LockException('Process changed during Redis inspection.');
            }
            if ($reply === 1) {
                return true;
            }
            if ($reply === 0) {
                return false;
            }
            if ($reply === 2 && $operation === 'acquire') {
                throw new CapacityException('Redis shared lease capacity exhausted.');
            }
            if ($reply === 3) {
                throw new LockException('Redis lease state or command is invalid.');
            }
            if ($reply === 5 && ($operation === 'acquire' || $operation === 'renew')) {
                throw new LockException('Insufficient Redis permissions for lease acquisition or renewal.');
            }
            throw $mutating
                ? new IndeterminateLockException('Invalid response to Redis mutation.')
                : new LockException('Invalid response to Redis inspection.');
        } finally {
            $this->busy = false;
        }
    }

    public function __clone(): void
    {
        throw new LogicException('A Redis lease manager cannot be cloned.');
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('A Redis lease manager cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A Redis lease manager cannot be unserialized.');
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Lock\Redis\Internal;

use Closure;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\Redis\RedisLeaseManager;
use LogicException;

/** @internal */
final class RedisLease implements LeaseInterface
{
    private bool $lost = false;
    private ?IndeterminateLockException $uncertain = null;

    /**
     * @param Closure(): void $assertProcess
     * @param Closure(): bool $held
     * @param Closure(): bool $release
     * @param Closure(int): bool $renew
     */
    public function __construct(
        public readonly string $key,
        public readonly LockMode $mode,
        private readonly Closure $assertProcess,
        private readonly Closure $held,
        private readonly Closure $release,
        private readonly Closure $renew,
    ) {}

    public function isHeld(): bool
    {
        $this->assertUsable();
        if ($this->lost) {
            return false;
        }
        $held = ($this->held)();
        $this->lost = !$held;
        return $held;
    }

    public function release(): bool
    {
        $this->assertUsable();
        if ($this->lost) {
            return false;
        }
        try {
            $released = ($this->release)();
        } catch (IndeterminateLockException $error) {
            $this->uncertain = $error;
            throw $error;
        }
        $this->lost = true;
        return $released;
    }

    public function renew(int $ttlMilliseconds): bool
    {
        $this->assertUsable();
        RedisLeaseManager::validateTtl($ttlMilliseconds);
        if ($this->lost) {
            return false;
        }
        try {
            $renewed = ($this->renew)($ttlMilliseconds);
        } catch (IndeterminateLockException $error) {
            $this->uncertain = $error;
            throw $error;
        }
        $this->lost = !$renewed;
        return $renewed;
    }

    private function assertUsable(): void
    {
        ($this->assertProcess)();
        if ($this->uncertain !== null) {
            throw new IndeterminateLockException('A previous lease mutation remains unconfirmed.', previous: $this->uncertain);
        }
    }

    public function __clone(): void
    {
        throw new LogicException('Redis lease ownership cannot be cloned.');
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('Redis lease ownership cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Redis lease ownership cannot be unserialized.');
    }
}

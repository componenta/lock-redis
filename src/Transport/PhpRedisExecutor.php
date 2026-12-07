<?php

declare(strict_types=1);

namespace Componenta\Lock\Redis\Transport;

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisScriptExecutorInterface;
use LogicException;
use Redis;
use Throwable;

/** A dedicated, caller-configured phpredis connection; no retries or redirects. */
final class PhpRedisExecutor implements RedisScriptExecutorInterface
{
    // PHP's poll timeout conversion uses signed 32-bit milliseconds and
    // truncates fractional milliseconds; phpredis first truncates to microseconds.
    private const float MIN_TIMEOUT_SECONDS = 0.001;
    private const float MAX_TIMEOUT_SECONDS = 2_147_482.0;

    private readonly int $pid;
    private bool $busy = false;
    private bool $failed = false;

    public function __construct(private readonly Redis $client)
    {
        $pid = getmypid();
        if ($pid === false) {
            throw new LockException('Cannot identify the current process.');
        }
        $this->pid = $pid;
        $this->validateClient();
    }

    public function execute(string $script, string $key, array $arguments, bool $mutating): mixed
    {
        $this->assertAvailable();
        $this->busy = true;
        try {
            $this->validateClient();
            // phpredis may parse a partial RESP integer line on EOF or timeout.
            // Its consumed-byte counters distinguish a complete canonical integer
            // reply from a truncated line without changing the script protocol.
            try {
                $receivedBefore = $this->receivedBytes();
            } catch (Throwable $error) {
                throw new LockException('Cannot establish Redis response framing baseline.', previous: $error);
            }
            // rawCommand bypasses client key-prefix and serialization transformations.
            // Do not retry even if the driver reports an apparent server error.
            try {
                $reply = $this->client->rawCommand('EVAL', $script, '1', $key, ...$arguments);
                if (getmypid() !== $this->pid || !is_int($reply)) {
                    throw new LockException('Unexpected Redis script response.');
                }
                $receivedAfter = $this->receivedBytes();
                if ($receivedAfter < $receivedBefore || $receivedAfter - $receivedBefore !== strlen((string) $reply) + 3) {
                    throw new LockException('Incomplete Redis integer response.');
                }
                return $reply;
            } catch (Throwable $error) {
                $this->failed = true;
                throw $mutating
                    ? new IndeterminateLockException('Redis mutation outcome is unknown; discard the connection.', previous: $error)
                    : new LockException('Redis inspection failed; discard the connection.', previous: $error);
            }
        } finally {
            $this->busy = false;
        }
    }

    private function receivedBytes(): int
    {
        return self::validateReceivedBytes($this->client->getTransferredBytes());
    }

    /**
     * Validate the external driver's flat [sent, received] pair at the boundary.
     * PHPStan's Redis stub has described it as an array of pairs.
     * @param array<array-key, mixed> $counters
     */
    private static function validateReceivedBytes(array $counters): int
    {
        $received = $counters[1] ?? null;
        if (!is_int($received) || $received < 0) {
            throw new LockException('Invalid Redis received-byte counter.');
        }
        return $received;
    }

    private function assertAvailable(): void
    {
        if (getmypid() !== $this->pid || $this->busy || $this->failed) {
            throw new LockException('Redis connection is inherited, busy or unusable.');
        }
    }

    private function validateClient(): void
    {
        try {
            // phpredis timeout getters can open a disconnected socket. Reject
            // disconnected clients and unsafe modes/retries before calling them.
            if (!$this->client->isConnected() || $this->client->getMode() !== Redis::ATOMIC
                || $this->client->getOption(Redis::OPT_MAX_RETRIES) !== 0) {
                throw new LockException('Use a connected, atomic phpredis client with zero retries.');
            }
            if (!self::validTimeout($this->client->getTimeout()) || !self::validTimeout($this->client->getReadTimeout())) {
                throw new LockException('Redis timeouts must be finite and between 0.001 and 2147482 seconds.');
            }
            if (getmypid() !== $this->pid || !$this->client->isConnected()) {
                throw new LockException('Redis connection or process changed during validation.');
            }
        } catch (LockException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new LockException('Cannot validate phpredis connection.', previous: $error);
        }
    }

    private static function validTimeout(float|false $seconds): bool
    {
        return $seconds !== false && is_finite($seconds)
            && $seconds >= self::MIN_TIMEOUT_SECONDS && $seconds <= self::MAX_TIMEOUT_SECONDS;
    }

    public function __clone(): void
    {
        throw new LogicException('A Redis executor cannot be cloned.');
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new LogicException('A Redis executor cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A Redis executor cannot be unserialized.');
    }
}

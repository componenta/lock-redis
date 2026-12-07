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
        $this->assertReady();
    }

    public function execute(string $script, string $key, array $arguments, bool $mutating): mixed
    {
        $this->assertReady();
        $this->busy = true;
        try {
            // rawCommand bypasses client key-prefix and serialization transformations.
            // Do not retry even if the driver reports an apparent server error.
            try {
                $reply = $this->client->rawCommand('EVAL', $script, '1', $key, ...$arguments);
                if (getmypid() !== $this->pid || !is_int($reply)) {
                    throw new LockException('Unexpected Redis script response.');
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

    private function assertReady(): void
    {
        if (getmypid() !== $this->pid || $this->busy || $this->failed) {
            throw new LockException('Redis connection is inherited, busy or unusable.');
        }
        try {
            $timeout = $this->client->getTimeout();
            $readTimeout = $this->client->getReadTimeout();
            if (!$this->client->isConnected() || $this->client->getMode() !== Redis::ATOMIC
                || $this->client->getOption(Redis::OPT_MAX_RETRIES) !== 0
                || $timeout === false || !is_finite($timeout) || $timeout <= 0
                || !is_finite($readTimeout) || $readTimeout <= 0) {
                throw new LockException('Use a connected, atomic phpredis client with zero retries and positive finite timeouts.');
            }
        } catch (LockException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new LockException('Cannot validate phpredis connection.', previous: $error);
        }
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

<?php

declare(strict_types=1);

namespace Componenta\Lock\Redis;

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;

/** Execute a trusted Lua script once against the authoritative Redis primary. */
interface RedisScriptExecutorInterface
{
    /**
     * Never replay a command, redirect to another authority or queue it in a transaction.
     * Return the raw Redis response; the manager validates the protocol.
     * @param list<string> $arguments
     * @throws IndeterminateLockException A mutation may have executed.
     * @throws LockException The requested mutation definitely did not apply, or a read failed.
     */
    public function execute(string $script, string $key, array $arguments, bool $mutating): mixed;
}

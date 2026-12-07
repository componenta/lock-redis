<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;

require_once __DIR__ . '/ReplyExecutor.php';

return [
    'preflight permission denial is definite and does not invalidate an existing grant' => static function (Closure $same): void {
        $executor = new ReplyExecutor([5, 1, 5, 1, 1]);
        $manager = new RedisLeaseManager($executor);
        $same(LockException::class, caught(static fn () => $manager->tryAcquireLease('key', 100))::class);
        $lease = $manager->tryAcquireLease('key', 100);
        $same(LockException::class, caught(static fn () => $lease->renew(200))::class);
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(5, count($executor->calls));
    },
    'permission code on a release response remains indeterminate' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 5]);
        $lease = (new RedisLeaseManager($executor))->tryAcquireLease('key', 100);
        $same(IndeterminateLockException::class, caught($lease->release(...))::class);
        $same(IndeterminateLockException::class, caught($lease->isHeld(...))::class);
        $same(2, count($executor->calls));
    },
];

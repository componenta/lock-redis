<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;

require_once __DIR__ . '/ReplyExecutor.php';

return [
    'reentrant acquisition is rejected without dispatch and outer ownership is retained' => static function (Closure $same): void {
        $manager = null;
        $calls = 0;
        $nested = null;
        $executor = new class(static function () use (&$manager, &$calls, &$nested): int {
            if (++$calls === 1) {
                $nested = caught(static fn () => $manager->tryAcquireLease('nested', 10));
            }
            return 1;
        }) implements RedisScriptExecutorInterface {
            public function __construct(private readonly Closure $run) {}
            public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): string|int|array|null
            {
                return ($this->run)();
            }
        };
        $manager = new RedisLeaseManager($executor);
        $lease = $manager->tryAcquireLease('outer', 100);
        $same(LockException::class, $nested::class);
        $same(1, $calls);
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(3, $calls);
    },
    'unexpected inspection failure retains ownership and preserves its original cause' => static function (Closure $same): void {
        $cause = new RuntimeException('Unexpected transport exception.');
        $executor = new ReplyExecutor([1, $cause, 1, 1]);
        $lease = (new RedisLeaseManager($executor))->tryAcquireLease('key', 100);
        $error = caught($lease->isHeld(...));
        $same(LockException::class, $error::class);
        $same($cause, $error->getPrevious());
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(4, count($executor->calls));
    },
    'serialized manager and handle cannot manufacture ownership' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 1, 1]);
        $manager = new RedisLeaseManager($executor);
        $lease = $manager->tryAcquireLease('key', 100);
        foreach ([$manager, $lease] as $object) {
            $class = $object::class;
            $payload = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
            $same(LogicException::class, caught(static fn () => unserialize($payload, ['allowed_classes' => [$class]]))::class);
        }
        $same(1, count($executor->calls));
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
    },
];

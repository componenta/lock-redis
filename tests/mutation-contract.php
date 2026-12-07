<?php

declare(strict_types=1);

use Componenta\Lock\Redis\RedisLeaseManager;

require_once __DIR__ . '/ReplyExecutor.php';

return [
    'one millisecond is a valid TTL and read or release commands carry no TTL' => static function (Closure $same): void {
        $executor = new ReplyExecutor([1, 1, 1, 1]);
        $lease = (new RedisLeaseManager($executor))->tryAcquireLease('key', 1);
        $same(true, $lease !== null);
        $same(true, $lease->renew(1));
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(['1', '1', '0', '0'], array_map(static fn (array $call): string => $call['arguments'][2], $executor->calls));
        $same([true, true, false, true], array_column($executor->calls, 'mutating'));
    },
];

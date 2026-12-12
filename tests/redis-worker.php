<?php

declare(strict_types=1);

use Componenta\Lock\LockWaiter;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';
$port = (int) $argv[1];
$namespace = $argv[2];
$path = $argv[3];
$client = new Redis();
if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0) || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
    throw new RuntimeException('Cannot configure worker connection.');
}
$manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($client)), $namespace);
$waiter = new LockWaiter(1);
for ($i = 0; $i < 100; ++$i) {
    $lease = $waiter->acquireLeaseWithin($manager, 'counter', 60_000, 10_000);
    if ($lease === null) {
        throw new RuntimeException('Worker acquisition timed out.');
    }
    try {
        $value = file_get_contents($path);
        if ($value === false || !ctype_digit($value)) {
            throw new RuntimeException('Invalid counter.');
        }
        usleep(100);
        if (file_put_contents($path, (string) ((int) $value + 1)) === false) {
            throw new RuntimeException('Counter write failed.');
        }
    } finally {
        if (!$lease->release()) {
            throw new RuntimeException('Worker lost ownership.');
        }
    }
}
$client->close();
echo "PASS 100 protected increments\n";

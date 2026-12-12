<?php

declare(strict_types=1);

use Componenta\Lock\LockMode;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

$root = dirname(__DIR__);
$loader = require $root . '/vendor/autoload.php';
if (count($argv) !== 5) {
    throw new InvalidArgumentException('Expected variant, source directory, owner count and sample count.');
}
[, $variant, $source, $preload, $samples] = $argv;
$port = getenv('LOCK_REDIS_TEST_PORT');
if (!in_array($variant, ['baseline', 'shared'], true)
    || !is_string($port) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
    || !in_array($preload, ['0', '32', '1023'], true)
    || !ctype_digit($samples) || (int) $samples < 1 || (int) $samples > 2000) {
    throw new InvalidArgumentException('Use the explicit disposable loopback benchmark fixture.');
}

$source = realpath($source);
if ($source === false || !is_file($source . '/RedisLeaseManager.php')) {
    throw new RuntimeException('Lock adapter source tree is missing.');
}
$loader->setPsr4('Componenta\\Lock\\Redis\\', [$source]);
if ((new ReflectionClass(RedisLeaseManager::class))->getFileName() !== $source . '/RedisLeaseManager.php') {
    throw new RuntimeException('Unexpected Lock adapter source revision loaded.');
}

function pairedLockClient(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 2.0, null, 0, 2.0)
        || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot initialize disposable benchmark connection.');
    }

    return $client;
}

$client = pairedLockClient((int) $port);
$observer = pairedLockClient((int) $port);
$namespace = 'migration-bench-' . bin2hex(random_bytes(12));
$key = "lock\0\xff";
$physicalKey = 'componenta:lock:v1:' . $namespace . ':' . bin2hex($key);
$executor = $variant === 'baseline'
    ? new \Componenta\Lock\Redis\Transport\PhpRedisExecutor($client)
    : new RedisScriptExecutor(new PhpRedisExecutor($client));
$manager = new RedisLeaseManager($executor, $namespace);
$mode = $preload === '0' ? LockMode::Exclusive : LockMode::Shared;
$ttl = 300_000;
$owners = [];
$times = ['latencies_ns' => [], 'acquire_ns' => [], 'held_ns' => [], 'renew_ns' => [], 'release_ns' => []];

try {
    for ($i = 0; $i < (int) $preload; ++$i) {
        $owner = $manager->tryAcquireLease($key, $ttl, LockMode::Shared);
        if ($owner === null) {
            throw new RuntimeException('Unable to prepare benchmark owners.');
        }
        $owners[] = $owner;
    }

    for ($i = 0; $i < 50 + (int) $samples; ++$i) {
        $start = hrtime(true);
        $lease = $manager->tryAcquireLease($key, $ttl, $mode);
        $acquired = hrtime(true);
        if ($lease === null || !$lease->isHeld()) {
            throw new RuntimeException('Measured lease acquisition or inspection failed.');
        }
        $held = hrtime(true);
        if (!$lease->renew($ttl)) {
            throw new RuntimeException('Measured lease renewal failed.');
        }
        $renewed = hrtime(true);
        if (!$lease->release()) {
            throw new RuntimeException('Measured lease release failed.');
        }
        $finished = hrtime(true);

        if ($i >= 50) {
            $times['latencies_ns'][] = $finished - $start;
            $times['acquire_ns'][] = $acquired - $start;
            $times['held_ns'][] = $held - $acquired;
            $times['renew_ns'][] = $renewed - $held;
            $times['release_ns'][] = $finished - $renewed;
        }
    }

    foreach ($owners as $owner) {
        if (!$owner->isHeld() || !$owner->release()) {
            throw new RuntimeException('A measured cycle invalidated a pre-existing owner.');
        }
    }
    $owners = [];
    if ($observer->exists($physicalKey) !== 0) {
        throw new RuntimeException('Measured cycles left a live lease record.');
    }

    echo json_encode(['variant' => $variant, 'profile' => (int) $preload, ...$times], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    try {
        $observer->del($physicalKey);
    } finally {
        $client->close();
        $observer->close();
    }
}

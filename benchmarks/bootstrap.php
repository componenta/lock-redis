<?php

declare(strict_types=1);

use Componenta\Lock\LeaseInterface;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require dirname(__DIR__) . '/tests/bootstrap.php';

function benchmarkPort(): int
{
    $port = getenv('LOCK_REDIS_TEST_PORT');
    if (!is_string($port) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
        || !extension_loaded('redis')) {
        throw new RuntimeException('Use phpredis and an explicit disposable loopback Redis port.');
    }
    return (int) $port;
}

function benchmarkManager(string $namespace): RedisLeaseManager
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', benchmarkPort(), 2.0, null, 0, 2.0)
        || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure benchmark Redis connection.');
    }
    return new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($client)), $namespace);
}

function benchmarkGrant(?LeaseInterface $lease): LeaseInterface
{
    if ($lease === null) {
        throw new RuntimeException('Unexpected contention.');
    }
    return $lease;
}

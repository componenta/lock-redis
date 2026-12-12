<?php

declare(strict_types=1);

use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';

// Opt in only on a disposable loopback instance with an ACL administrator.
// This test creates and removes a random user and its isolated lease keys.
$portText = getenv('LOCK_REDIS_TEST_PORT');
if (!is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535) {
    throw new RuntimeException('Set LOCK_REDIS_TEST_PORT to a disposable local Redis instance.');
}
if (!extension_loaded('redis')) {
    throw new RuntimeException('phpredis 6.x is required for the Redis ACL integration suite.');
}
$port = (int) $portText;
$namespace = 'acl-test-' . bin2hex(random_bytes(16));
$user = $namespace;
$password = bin2hex(random_bytes(32));
$prefix = 'componenta:lock:v1:' . $namespace . ':';
$physicalKey = $prefix . bin2hex('lease');

function aclConnection(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0) || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure the disposable Redis connection.');
    }
    return $client;
}
function aclSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Unexpected ACL test outcome: ' . var_export($actual, true));
    }
}
function aclSet(Redis $admin, string $user, string ...$rules): void
{
    $reply = $admin->rawCommand('ACL', 'SETUSER', $user, ...$rules);
    if ($reply !== true && $reply !== 'OK') {
        throw new RuntimeException('Cannot configure the temporary ACL user.');
    }
}
function definiteDenial(Closure $operation): void
{
    try {
        $operation();
    } catch (LockException $error) {
        aclSame(LockException::class, $error::class);
        return;
    }
    throw new RuntimeException('Expected a definite permission denial.');
}

$admin = aclConnection($port);
$limited = null;
$created = false;
try {
    aclSet($admin, $user, 'reset', 'on', '>' . $password, '~' . $prefix . '*', '+eval', '+time', '+zcard', '+zscore',
        '+zremrangebyscore', '+zrange', '+zrevrange', '+zadd', '+zrem', '+pexpireat');
    $created = true;
    $limited = aclConnection($port);
    if (!$limited->auth([$user, $password])) {
        throw new RuntimeException('Cannot authenticate the temporary ACL user.');
    }
    $manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($limited)), $namespace);
    foreach (['zadd', 'zrevrange', 'pexpireat', 'zrem'] as $command) {
        aclSet($admin, $user, '-' . $command);
        definiteDenial(static fn () => $manager->tryAcquireLease('lease', 30_000));
        aclSame(0, $admin->rawCommand('EXISTS', $physicalKey));
        aclSet($admin, $user, '+' . $command);
    }
    echo "PASS denied acquisition leaves no physical lease key\n";

    $lease = $manager->tryAcquireLease('lease', 30_000);
    if ($lease === null) {
        throw new RuntimeException('Expected a confirmed grant after restoring permissions.');
    }
    $expiry = $admin->rawCommand('PEXPIRETIME', $physicalKey);
    if (!is_int($expiry) || $expiry <= 0) {
        throw new RuntimeException('Expected a finite absolute key expiry.');
    }
    foreach (['zadd', 'zrevrange', 'pexpireat'] as $command) {
        aclSet($admin, $user, '-' . $command);
        definiteDenial(static fn () => $lease->renew(100_000));
        aclSame($expiry, $admin->rawCommand('PEXPIRETIME', $physicalKey));
        aclSame(true, $lease->isHeld());
        aclSet($admin, $user, '+' . $command);
    }
    aclSame(true, $lease->release());
    aclSame(0, $admin->rawCommand('EXISTS', $physicalKey));
    echo "PASS denied renewal preserves the original grant and expiry\n";
} finally {
    try {
        if ($limited !== null) {
            $limited->close();
        }
    } finally {
        try {
            // No other participant uses this randomly generated test namespace.
            $admin->rawCommand('DEL', $physicalKey);
            if ($created) {
                $admin->rawCommand('ACL', 'DELUSER', $user);
            }
        } finally {
            $admin->close();
        }
    }
}

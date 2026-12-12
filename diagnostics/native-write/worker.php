<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require dirname(__DIR__, 2) . '/tests/bootstrap.php';

// One disposable PHP process and one fault per operation; never preload the
// interposer into the server or a production client.
$target = $argv[1] ?? '';
$portText = getenv('LOCK_REDIS_TEST_PORT');
$log = getenv('LOCK_SHORT_WRITE_LOG');
if (!in_array($target, ['acquire', 'renew', 'release', 'held'], true)
    || !is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535
    || !is_string($log) || !is_file($log) || file_get_contents($log) !== '' || !extension_loaded('redis')) {
    throw new RuntimeException('Use phpredis, a disposable loopback test port and an empty private event log.');
}

function nativeSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function nativeClient(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0)
        || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure disposable Redis connection.');
    }
    return $client;
}

/** @param class-string<LockException> $expected */
function nativeFailure(string $expected, Closure $operation): void
{
    try {
        $operation();
    } catch (LockException $error) {
        nativeSame($expected, $error::class);
        return;
    }
    throw new RuntimeException('Expected a lease operation failure.');
}

function nativeGrant(?LeaseInterface $lease): LeaseInterface
{
    if ($lease === null) {
        throw new RuntimeException('Unexpected contention.');
    }
    return $lease;
}

$namespace = 'short-write-' . bin2hex(random_bytes(16));
$prefix = 'componenta:lock:v1:' . $namespace . ':';
$key = $prefix . bin2hex('lease');
$subject = nativeClient((int) $portText);
$direct = nativeClient((int) $portText);
try {
    $manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($subject)), $namespace);
    $observer = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($direct)), $namespace);
    $lease = $target === 'acquire' ? null : nativeGrant($manager->tryAcquireLease('lease', 60_000));
    $expiry = $target === 'acquire' ? null : $direct->rawCommand('PEXPIRETIME', $key);
    if ($lease !== null && (!is_int($expiry) || $expiry <= 0)) {
        throw new RuntimeException('Missing original expiry.');
    }
    if (!putenv('LOCK_SHORT_WRITE_MARKER=' . $namespace) || !putenv('LOCK_SHORT_WRITE_ARM=1')) {
        throw new RuntimeException('Cannot arm the native fixture.');
    }
    try {
        $operation = match ($target) {
            'acquire' => static fn () => $manager->tryAcquireLease('lease', 60_000),
            'renew' => static fn () => $lease->renew(120_000),
            'release' => $lease->release(...),
            'held' => $lease->isHeld(...),
        };
        nativeFailure($target === 'held' ? LockException::class : IndeterminateLockException::class, $operation);
        $events = file_get_contents($log);
        // Require an actual positive short send followed by an injected EPIPE.
        // A missing hook, full send, or replay cannot pass this assertion.
        if (!is_string($events) || preg_match('/\ASHORT ([0-9]+) ([0-9]+)\n(?:EPIPE [0-9]+ -1\n)+\z/', $events, $matches) !== 1
            || (int) $matches[2] <= 0 || (int) $matches[1] - (int) $matches[2] !== 3) {
            throw new RuntimeException('Native fault was not observed exactly as intended: ' . var_export($events, true));
        }
        if ($lease !== null) {
            $expected = $target === 'held' ? LockException::class : IndeterminateLockException::class;
            foreach ([$lease->isHeld(...), $lease->release(...), static fn () => $lease->renew(60_000)] as $attempt) {
                nativeFailure($expected, $attempt);
            }
        }
        nativeFailure(LockException::class, static fn () => $manager->tryAcquireLease('other', 60_000));
        nativeSame($events, file_get_contents($log));
    } finally {
        putenv('LOCK_SHORT_WRITE_ARM=0');
        // Drop the incomplete request on the subject socket before inspecting.
        if ($subject->isConnected()) {
            $subject->close();
        }
    }
    if ($target === 'acquire') {
        nativeSame(0, $direct->rawCommand('EXISTS', $key));
        nativeSame(true, nativeGrant($observer->tryAcquireLease('lease', 60_000))->release());
    } else {
        nativeSame($expiry, $direct->rawCommand('PEXPIRETIME', $key));
        nativeSame(1, $direct->rawCommand('ZCARD', $key));
        nativeSame(null, $observer->tryAcquireLease('lease', 60_000));
    }
    nativeSame(0, $direct->rawCommand('EXISTS', $prefix . bin2hex('other')));
    printf("PASS native short write %s: %s bytes sent of %s, EPIPE, no replay, unchanged server state\n",
        $target, $matches[2], $matches[1]);
} finally {
    putenv('LOCK_SHORT_WRITE_ARM=0');
    if ($subject->isConnected()) {
        $subject->close();
    }
    try {
        // This random namespace is owned exclusively by the disposable fixture.
        $direct->rawCommand('DEL', $key, $prefix . bin2hex('other'));
    } finally {
        $direct->close();
    }
}

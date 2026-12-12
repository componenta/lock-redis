<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';

$portText = getenv('LOCK_REDIS_TEST_PORT');
if (!is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535) {
    throw new RuntimeException('Set LOCK_REDIS_TEST_PORT to a disposable local Redis instance.');
}
if (!extension_loaded('redis')) {
    throw new RuntimeException('phpredis is required for the network regression suite.');
}
$port = (int) $portText;
$fault = $argv[1] ?? 'drop';
if (!in_array($fault, ['drop', 'partial-close', 'partial-timeout', 'request-close', 'request-timeout', 'reply-timeout'], true)) {
    throw new InvalidArgumentException('Invalid network fault.');
}
$requestTruncated = str_starts_with($fault, 'request-');

function netSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function netClient(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0)
        || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure the disposable Redis connection.');
    }
    return $client;
}

/** @param class-string<LockException> $expected */
function netFailure(string $expected, Closure $operation): void
{
    try {
        $operation();
    } catch (LockException $error) {
        netSame($expected, $error::class);
        return;
    }
    throw new RuntimeException('Expected a lease operation failure.');
}

function netGrant(?LeaseInterface $lease): LeaseInterface
{
    if ($lease === null) {
        throw new RuntimeException('Unexpected contention.');
    }
    return $lease;
}

// Use a new proxy and random namespace for each independent fault scenario.
// No process or socket is connected to a non-loopback or production endpoint.
foreach (['acquire', 'renew', 'release', 'held'] as $target) {
    $namespace = 'network-' . bin2hex(random_bytes(16));
    $physicalKey = 'componenta:lock:v1:' . $namespace . ':' . bin2hex('lease');
    $process = proc_open(['python3', __DIR__ . '/resp-drop-proxy.py', (string) $port, $target, $fault],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start loopback fault proxy.');
    }
    fclose($pipes[0]);
    $direct = $proxied = null;
    $events = $errors = '';
    try {
        stream_set_timeout($pipes[1], 5);
        $ready = fgets($pipes[1]);
        if ($ready === false || !ctype_digit(trim($ready)) || (int) trim($ready) < 1 || (int) trim($ready) > 65535) {
            throw new RuntimeException('Fault proxy did not report a valid port.');
        }
        $direct = netClient($port);
        $proxied = netClient((int) trim($ready));
        $manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($proxied)), $namespace);
        $observer = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($direct)), $namespace);

        if ($target === 'acquire') {
            netFailure(IndeterminateLockException::class, static fn () => $manager->tryAcquireLease('lease', 30_000));
            if ($requestTruncated) {
                // Incomplete outbound frame did not execute on Redis.
                netSame(0, $direct->rawCommand('EXISTS', $physicalKey));
                $replacement = netGrant($observer->tryAcquireLease('lease', 30_000));
                netSame(true, $replacement->release());
            } else {
                // Redis committed the grant; a different connection must see contention.
                netSame(null, $observer->tryAcquireLease('lease', 30_000));
            }
        } else {
            $lease = netGrant($manager->tryAcquireLease('lease', 30_000));
            if ($target === 'renew') {
                $before = $direct->rawCommand('PEXPIRETIME', $physicalKey);
                if (!is_int($before) || $before <= 0) {
                    throw new RuntimeException('Expected a finite original expiry.');
                }
                netFailure(IndeterminateLockException::class, static fn () => $lease->renew(120_000));
                $after = $direct->rawCommand('PEXPIRETIME', $physicalKey);
                if ($requestTruncated) {
                    netSame($before, $after);
                } else {
                    netSame(true, is_int($after) && $after >= $before + 60_000);
                }
                netSame(null, $observer->tryAcquireLease('lease', 30_000));
            } elseif ($target === 'release') {
                netFailure(IndeterminateLockException::class, $lease->release(...));
                if ($requestTruncated) {
                    // The original owner is still present. No replay may remove it.
                    netSame(null, $observer->tryAcquireLease('lease', 30_000));
                    netSame(1, $direct->rawCommand('ZCARD', $physicalKey));
                    netFailure(IndeterminateLockException::class, $lease->release(...));
                    netSame(null, $observer->tryAcquireLease('lease', 30_000));
                } else {
                    $replacement = netGrant($observer->tryAcquireLease('lease', 30_000));
                    netFailure(IndeterminateLockException::class, $lease->release(...));
                    netSame(true, $replacement->isHeld());
                    netSame(true, $replacement->release());
                }
            } else {
                netFailure(LockException::class, $lease->isHeld(...));
                netSame(null, $observer->tryAcquireLease('lease', 30_000));
                // No false report of loss. The unusable transport rejects further work.
                netFailure(LockException::class, $lease->release(...));
            }
            if ($target !== 'held') {
                foreach ([$lease->isHeld(...), $lease->release(...), static fn () => $lease->renew(30_000)] as $attempt) {
                    netFailure(IndeterminateLockException::class, $attempt);
                }
            }
        }
        // A failed native executor must never dispatch another independent mutation.
        netFailure(LockException::class, static fn () => $manager->tryAcquireLease('other', 30_000));
    } finally {
        try {
            if ($proxied !== null && $proxied->isConnected()) {
                $proxied->close();
            }
            if ($direct !== null) {
                try {
                    // Only this test's exact random keys, on the disposable server.
                    $direct->rawCommand('DEL', $physicalKey, 'componenta:lock:v1:' . $namespace . ':' . bin2hex('other'));
                } finally {
                    $direct->close();
                }
            }
        } finally {
            // The proxy remains available for retries until the client is finished.
            proc_terminate($process);
            $events = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
    netSame('', $errors);
    $event = ($requestTruncated ? 'TRUNCATE ' : 'DROP ') . $target;
    $expected = $target === 'acquire' ? ['EVAL acquire', $event]
        : ['EVAL acquire', 'EVAL ' . $target, $event];
    netSame($expected, explode("\n", trim($events)));
    $outcome = $requestTruncated ? 'unapplied request' : 'confirmed operation';
    echo "PASS Redis $target, $fault: $outcome, no command replay\n";
}

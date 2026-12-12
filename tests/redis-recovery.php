<?php

declare(strict_types=1);

use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';

// Explicitly opt in to a disposable local AOF Redis instance. The caller
// controls its shutdown/restart; this script never stops or reconfigures Redis.
$portText = getenv('LOCK_REDIS_TEST_PORT');
if (!is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535) {
    throw new RuntimeException('Set LOCK_REDIS_TEST_PORT to a disposable local Redis instance.');
}
if (!extension_loaded('redis')) {
    throw new RuntimeException('phpredis is required for recovery testing.');
}
$phase = $argv[1] ?? '';
$fixture = $argv[2] ?? '';
if (!in_array($phase, ['seed', 'verify'], true) || $fixture === '') {
    throw new InvalidArgumentException('Use seed|verify and a private fixture path.');
}
function recoverySame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function recoveryGrant(?LeaseInterface $lease): LeaseInterface
{
    if ($lease === null) {
        throw new RuntimeException('Unexpected contention.');
    }
    return $lease;
}
function recoveryRunId(Redis $client): string
{
    $info = $client->rawCommand('INFO', 'server');
    if (!is_string($info) || preg_match('/^run_id:([0-9a-f]{40})\r?$/m', $info, $matches) !== 1) {
        throw new RuntimeException('Cannot establish server run ID.');
    }
    return $matches[1];
}
function recoveryExpiry(Redis $client, string $namespace, string $key): int
{
    $value = $client->rawCommand('PEXPIRETIME', 'componenta:lock:v1:' . $namespace . ':' . bin2hex($key));
    if (!is_int($value) || $value <= 0) {
        throw new RuntimeException('Expected a finite absolute expiry.');
    }
    return $value;
}
$client = new Redis();
if (!$client->connect('127.0.0.1', (int) $portText, 1.0, null, 0, 1.0)
    || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
    throw new RuntimeException('Cannot configure test connection.');
}
try {
    $runId = recoveryRunId($client);
    if ($phase === 'seed') {
        $namespace = 'recovery-' . bin2hex(random_bytes(16));
        $manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($client)), $namespace);
        $exclusive = recoveryGrant($manager->tryAcquireLease('exclusive', 180_000));
        $long = recoveryGrant($manager->tryAcquireLease('mixed', 180_000, LockMode::Shared));
        $short = recoveryGrant($manager->tryAcquireLease('mixed', 180_000, LockMode::Shared));
        recoverySame(true, $short->renew(1_500));
        $renewed = recoveryGrant($manager->tryAcquireLease('renewed', 1_500));
        recoverySame(true, $renewed->renew(180_000));
        $expired = recoveryGrant($manager->tryAcquireLease('expired', 1_500));
        $released = recoveryGrant($manager->tryAcquireLease('released', 180_000));
        recoverySame(true, $released->release());
        $expiries = [];
        foreach (['exclusive', 'mixed', 'renewed'] as $key) {
            $expiries[$key] = recoveryExpiry($client, $namespace, $key);
        }
        $data = json_encode(['namespace' => $namespace, 'runId' => $runId, 'expiries' => $expiries], JSON_THROW_ON_ERROR);
        if (file_put_contents($fixture, $data, LOCK_EX) !== strlen($data)) {
            throw new RuntimeException('Cannot persist recovery fixture.');
        }
        // Deliberately abandon confirmed live grants; no automatic release.
        echo "PASS seeded confirmed live, shortened, renewed, released and expiring leases\n";
        return;
    }

    $raw = file_get_contents($fixture);
    if ($raw === false) {
        throw new RuntimeException('Missing seed fixture.');
    }
    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    $namespace = $data['namespace'];
    if (!is_string($namespace) || preg_match('/\Arecovery-[0-9a-f]{32}\z/', $namespace) !== 1
        || !is_string($data['runId']) || $data['runId'] === $runId) {
        throw new RuntimeException('Expected a restarted server and a valid isolated namespace.');
    }
    $manager = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($client)), $namespace);
    $keyPrefix = 'componenta:lock:v1:' . $namespace . ':';
    try {
        foreach (['exclusive', 'mixed', 'renewed'] as $key) {
            recoverySame($data['expiries'][$key], recoveryExpiry($client, $namespace, $key));
        }
        recoverySame(null, $manager->tryAcquireLease('exclusive', 30_000));
        recoverySame(null, $manager->tryAcquireLease('exclusive', 30_000, LockMode::Shared));
        recoverySame(null, $manager->tryAcquireLease('renewed', 30_000));
        recoverySame(null, $manager->tryAcquireLease('mixed', 30_000));
        $reader = recoveryGrant($manager->tryAcquireLease('mixed', 30_000, LockMode::Shared));
        // The expired short reader was pruned; one old reader and one new remain.
        recoverySame(2, $client->rawCommand('ZCARD', $keyPrefix . bin2hex('mixed')));
        recoverySame(true, $reader->renew(40_000));
        recoverySame(true, $reader->release());
        recoverySame(null, $manager->tryAcquireLease('mixed', 30_000));
        recoverySame($data['expiries']['mixed'], recoveryExpiry($client, $namespace, 'mixed'));
        echo "PASS confirmed live grants and absolute expiry survive AOF restart\n";
        foreach (['expired', 'released'] as $key) {
            $replacement = recoveryGrant($manager->tryAcquireLease($key, 30_000));
            recoverySame(true, $replacement->isHeld());
            recoverySame(true, $replacement->release());
        }
        echo "PASS expired and released grants do not resurrect after restart\n";
    } finally {
        // This fixture owns these exact keys and has no live external writers.
        $client->rawCommand('DEL', ...array_map(static fn (string $key): string => $keyPrefix . bin2hex($key),
            ['exclusive', 'mixed', 'renewed', 'expired', 'released']));
    }
} finally {
    $client->close();
}

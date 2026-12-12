<?php

declare(strict_types=1);

use Componenta\Lock\CapacityException;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockException;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';

// Deliberately opt in, only against a disposable loopback test Redis server.
// Never run against production: this test creates temporary lease keys.
$portText = getenv('LOCK_REDIS_TEST_PORT');
if (!is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535) {
    throw new RuntimeException('Set LOCK_REDIS_TEST_PORT to a disposable local Redis instance.');
}
if (!extension_loaded('redis')) {
    throw new RuntimeException('phpredis 6.x is required for the Redis integration suite.');
}
$port = (int) $portText;
$namespace = 'test-' . bin2hex(random_bytes(16));
function connection(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0) || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure the disposable Redis connection.');
    }
    return $client;
}
function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function untilLost(LeaseInterface $lease): void
{
    $start = hrtime(true);
    while ($lease->isHeld()) {
        if (hrtime(true) - $start >= 5_000_000_000) {
            throw new RuntimeException('Lease did not expire within the test budget.');
        }
        usleep(1_000);
    }
}
function granted(?LeaseInterface $lease): LeaseInterface
{
    if ($lease === null) {
        throw new RuntimeException('Unexpected contention.');
    }
    return $lease;
}
$aClient = connection($port);
$bClient = connection($port);
$a = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($aClient)), $namespace);
$b = new RedisLeaseManager(new RedisScriptExecutor(new PhpRedisExecutor($bClient)), $namespace);
$handles = [];
try {
    $first = $handles[] = granted($a->tryAcquireLease('exclusive', 30_000));
    same(null, $b->tryAcquireLease('exclusive', 30_000));
    same(null, $b->tryAcquireLease('exclusive', 30_000, LockMode::Shared));
    same(true, $first->release());
    $next = $handles[] = granted($b->tryAcquireLease('exclusive', 30_000));
    same(false, $first->release());
    same(true, $next->isHeld());
    same(true, $next->release());
    echo "PASS exclusive ownership across two connections\n";

    $reader = $handles[] = granted($a->tryAcquireLease('shared', 30_000, LockMode::Shared));
    $other = $handles[] = granted($b->tryAcquireLease('shared', 30_000, LockMode::Shared));
    same(null, $b->tryAcquireLease('shared', 30_000));
    same(true, $reader->release());
    same(null, $a->tryAcquireLease('shared', 30_000));
    same(true, $other->release());
    same(true, granted($a->tryAcquireLease('shared', 30_000))->release());
    echo "PASS shared ownership and conditional release\n";

    $old = $handles[] = granted($a->tryAcquireLease('expiry', 100));
    // Do not inspect the old handle before the stale mutation: its request
    // must reach Redis, not be short-circuited by local terminal state.
    $waiter = new LockWaiter(5);
    $replacement = $handles[] = granted($waiter->acquireLeaseWithin($b, 'expiry', 30_000, 5_000));
    same(false, $old->renew(30_000));
    same(true, $replacement->isHeld());
    same(true, $replacement->release());
    $old = $handles[] = granted($a->tryAcquireLease('expiry', 100));
    $replacement = $handles[] = granted($waiter->acquireLeaseWithin($b, 'expiry', 30_000, 5_000));
    same(false, $old->release());
    same(true, $replacement->isHeld());
    same(true, $replacement->release());
    echo "PASS expired handles cannot renew or release a successor\n";

    $short = $handles[] = granted($a->tryAcquireLease('mixed', 30_000, LockMode::Shared));
    $long = $handles[] = granted($b->tryAcquireLease('mixed', 30_000, LockMode::Shared));
    same(true, $short->renew(100));
    untilLost($short);
    same(true, $long->isHeld());
    same(null, $a->tryAcquireLease('mixed', 30_000));
    same(true, $long->release());
    same(true, granted($a->tryAcquireLease('mixed', 30_000))->release());
    echo "PASS shorter renewal expires independently of another reader\n";

    $first = $handles[] = granted($a->tryAcquireLease('01', 30_000));
    $other = $handles[] = granted($b->tryAcquireLease('1', 30_000));
    $binary = $handles[] = granted($b->tryAcquireLease("\xff", 30_000));
    same(true, $first->release()); same(true, $other->release()); same(true, $binary->release());
    echo "PASS exact binary keys\n";

    $readers = [];
    for ($i = 0; $i < RedisLeaseManager::MAX_SHARED_OWNERS; ++$i) {
        $readers[] = $handles[] = granted($a->tryAcquireLease('capacity', 60_000, LockMode::Shared));
    }
    $caught = false;
    try { $b->tryAcquireLease('capacity', 60_000, LockMode::Shared); } catch (CapacityException) { $caught = true; }
    same(true, $caught);
    same(null, $b->tryAcquireLease('capacity', 60_000));
    same(true, $readers[0]->release());
    same(true, granted($b->tryAcquireLease('capacity', 60_000, LockMode::Shared))->release());
    foreach ($readers as $reader) { $reader->release(); }
    echo "PASS capacity is distinct from contention and is reclaimable\n";

    $aClient->multi(Redis::PIPELINE);
    $caught = false;
    try { $a->tryAcquireLease('pipeline', 100); } catch (LockException) { $caught = true; }
    // Discard the empty pipeline without executing any queued lease operation.
    $aClient->discard();
    same(true, $caught);
    same(true, granted($b->tryAcquireLease('pipeline', 30_000))->release());
    echo "PASS pipeline mode is rejected before dispatch\n";
} finally {
    foreach ($handles as $handle) {
        try { $handle->release(); } catch (LockException) { /* TTL is the bounded fallback. */ }
    }
    $aClient->close();
    $bClient->close();
}

// Independently started processes open their own Redis connections; no inherited
// sockets, no shared PHP manager and no file lock around the counter itself.
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lock-redis-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create private counter fixture.');
}
$path = $directory . DIRECTORY_SEPARATOR . 'counter';
$workers = [];
try {
    if (file_put_contents($path, '0') !== 1) {
        throw new RuntimeException('Cannot initialize counter.');
    }
    for ($i = 0; $i < 6; ++$i) {
        $output = $directory . DIRECTORY_SEPARATOR . 'worker-' . $i;
        $process = proc_open([PHP_BINARY, __DIR__ . '/redis-worker.php', (string) $port, $namespace, $path],
            [0 => ['pipe', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output . '.err', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start worker.');
        }
        fclose($pipes[0]);
        $workers[] = [$process, $output];
    }
    $deadline = hrtime(true) + 30_000_000_000;
    foreach ($workers as [$process, $output]) {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (hrtime(true) >= $deadline) { throw new RuntimeException('Worker timed out.'); }
            usleep(1_000);
        } while (true);
        same(0, $status['exitcode']);
        same('', file_get_contents($output . '.err'));
        same('PASS 100 protected increments', trim(file_get_contents($output)));
    }
    same('600', file_get_contents($path));
    echo "PASS six concurrent clients committed 600 increments without loss\n";
} finally {
    foreach ($workers as [$process, $output]) {
        if (proc_get_status($process)['running']) { proc_terminate($process, 9); }
        proc_close($process);
    }
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir($directory);
}

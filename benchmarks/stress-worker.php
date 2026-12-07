<?php

declare(strict_types=1);

use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;

require __DIR__ . '/bootstrap.php';

$directory = $argv[1];
$namespace = $argv[2];
$id = (int) $argv[3];
$iterations = (int) $argv[4];

// The observation lock protects only the observer's counters. It is never
// held while reading or writing the protected resource or during the delay.
function observe($stream, bool $exclusive, bool $enter): void
{
    if (!flock($stream, LOCK_EX)) {
        throw new RuntimeException('Cannot lock the independent observer.');
    }
    try {
        rewind($stream);
        $raw = stream_get_contents($stream);
        if ($raw === false) {
            throw new RuntimeException('Cannot read observer.');
        }
        $state = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if ($enter) {
            if ($state['writers'] !== 0 || ($exclusive && $state['readers'] !== 0)) {
                throw new RuntimeException('OVERLAP: incompatible critical sections.');
            }
            if ($exclusive) {
                ++$state['writers'];
            } else {
                ++$state['readers'];
                $state['maxReaders'] = max($state['maxReaders'], $state['readers']);
            }
        } elseif ($exclusive) {
            --$state['writers'];
            ++$state['writes'];
        } else {
            --$state['readers'];
            ++$state['reads'];
        }
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        rewind($stream);
        if (!ftruncate($stream, 0) || fwrite($stream, $json) !== strlen($json) || !fflush($stream)) {
            throw new RuntimeException('Cannot update observer.');
        }
    } finally {
        flock($stream, LOCK_UN);
    }
}

$manager = benchmarkManager($namespace);
$waiter = new LockWaiter(1);
$observer = fopen($directory . '/observer.json', 'r+b');
if ($observer === false) {
    throw new RuntimeException('Cannot open observer fixture.');
}
try {
    $deadline = hrtime(true) + 10_000_000_000;
    while (!is_file($directory . '/start')) {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('Worker start barrier timed out.');
        }
        clearstatcache();
        usleep(1_000);
    }
    for ($i = 0; $i < $iterations; ++$i) {
        $exclusive = ($id + $i) % 4 === 0;
        $mode = $exclusive ? LockMode::Exclusive : LockMode::Shared;
        $lease = benchmarkGrant($waiter->acquireLeaseWithin($manager, 'counter', 120_000, 30_000, $mode));
        try {
            observe($observer, $exclusive, true);
            try {
                $value = file_get_contents($directory . '/counter');
                if ($value === false || !ctype_digit($value)) {
                    throw new RuntimeException('Invalid protected counter.');
                }
                usleep(150);
                if ($exclusive) {
                    $new = (string) ((int) $value + 1);
                    if (file_put_contents($directory . '/counter', $new) !== strlen($new)) {
                        throw new RuntimeException('Cannot update protected counter.');
                    }
                } elseif (file_get_contents($directory . '/counter') !== $value) {
                    throw new RuntimeException('Protected data changed during a shared lease.');
                }
            } finally {
                observe($observer, $exclusive, false);
            }
        } finally {
            if (!$lease->release()) {
                throw new RuntimeException('Worker lost ownership.');
            }
        }
    }
} finally {
    fclose($observer);
}
echo "PASS $iterations mixed critical sections\n";

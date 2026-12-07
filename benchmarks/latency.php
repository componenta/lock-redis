<?php

declare(strict_types=1);

use Componenta\Lock\LockMode;

require __DIR__ . '/bootstrap.php';

// No assertions about absolute latency on shared CI hardware.
$cycles = 5_000;
$ttl = 300_000;
foreach ([['exclusive', LockMode::Exclusive, 0], ['shared-32', LockMode::Shared, 32],
    ['shared-near-capacity', LockMode::Shared, 1023]] as [$name, $mode, $preload]) {
    $manager = benchmarkManager('bench-' . bin2hex(random_bytes(16)));
    $owners = [];
    try {
        for ($i = 0; $i < $preload; ++$i) {
            $owners[] = benchmarkGrant($manager->tryAcquireLease('key', $ttl, LockMode::Shared));
        }
        // Warm up the same operation path without consuming a sample.
        $warm = benchmarkGrant($manager->tryAcquireLease('key', $ttl, $mode));
        if (!$warm->release()) {
            throw new RuntimeException('Warm-up release failed.');
        }
        $samples = ['acquire' => [], 'held' => [], 'renew' => [], 'release' => []];
        $totalStart = hrtime(true);
        for ($i = 0; $i < $cycles; ++$i) {
            $start = hrtime(true);
            $lease = benchmarkGrant($manager->tryAcquireLease('key', $ttl, $mode));
            $samples['acquire'][] = hrtime(true) - $start;
            $start = hrtime(true);
            if (!$lease->isHeld()) {
                throw new RuntimeException('Confirmed owner unexpectedly lost.');
            }
            $samples['held'][] = hrtime(true) - $start;
            $start = hrtime(true);
            if (!$lease->renew($ttl)) {
                throw new RuntimeException('Renewal unexpectedly lost ownership.');
            }
            $samples['renew'][] = hrtime(true) - $start;
            $start = hrtime(true);
            if (!$lease->release()) {
                throw new RuntimeException('Release unexpectedly lost ownership.');
            }
            $samples['release'][] = hrtime(true) - $start;
        }
        $elapsed = (hrtime(true) - $totalStart) / 1e9;
        printf("BENCH %s: %d operations, %.3f s, %.0f ops/s\n", $name, $cycles * 4, $elapsed, $cycles * 4 / $elapsed);
        foreach ($samples as $operation => $times) {
            sort($times, SORT_NUMERIC);
            $quantile = static fn (float $p): float => $times[(int) ceil(count($times) * $p) - 1] / 1e3;
            printf("LATENCY %s %s: p50=%.2f us p95=%.2f us p99=%.2f us\n",
                $name, $operation, $quantile(0.50), $quantile(0.95), $quantile(0.99));
        }
        foreach ($owners as $owner) {
            if (!$owner->isHeld()) {
                throw new RuntimeException('Benchmark invalidated a pre-existing shared owner.');
            }
        }
    } finally {
        foreach ($owners as $owner) {
            $owner->release();
        }
    }
}

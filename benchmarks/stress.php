<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

benchmarkPort();
$workers = 16;
$iterations = 400;
$namespace = 'stress-' . bin2hex(random_bytes(16));
$directory = sys_get_temp_dir() . '/lock-stress-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create private fixture.');
}
$processes = [];
try {
    if (file_put_contents($directory . '/counter', '0') !== 1) {
        throw new RuntimeException('Cannot initialize counter.');
    }
    $initial = json_encode(['readers' => 0, 'writers' => 0, 'maxReaders' => 0, 'writes' => 0, 'reads' => 0], JSON_THROW_ON_ERROR);
    if (file_put_contents($directory . '/observer.json', $initial) !== strlen($initial)) {
        throw new RuntimeException('Cannot initialize observer.');
    }
    for ($id = 0; $id < $workers; ++$id) {
        $log = $directory . '/worker-' . $id;
        $process = proc_open([PHP_BINARY, __DIR__ . '/stress-worker.php', $directory, $namespace, (string) $id, (string) $iterations],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log . '.err', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start worker.');
        }
        fclose($pipes[0]);
        $processes[] = [$process, $log];
    }
    $start = hrtime(true);
    if (file_put_contents($directory . '/start', '1') !== 1) {
        throw new RuntimeException('Cannot release start barrier.');
    }
    $deadline = $start + 90_000_000_000;
    foreach ($processes as [$process, $log]) {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) { break; }
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Stress test timed out.');
            }
            usleep(1_000);
        } while (true);
        if ($status['exitcode'] !== 0 || file_get_contents($log . '.err') !== ''
            || trim((string) file_get_contents($log)) !== "PASS $iterations mixed critical sections") {
            throw new RuntimeException('Stress worker failed: ' . file_get_contents($log . '.err'));
        }
    }
    $elapsed = (hrtime(true) - $start) / 1e9;
    $state = json_decode((string) file_get_contents($directory . '/observer.json'), true, flags: JSON_THROW_ON_ERROR);
    $expectedWrites = intdiv($workers * $iterations, 4);
    if ($state['readers'] !== 0 || $state['writers'] !== 0 || $state['maxReaders'] < 2
        || $state['writes'] !== $expectedWrites || $state['reads'] !== $workers * $iterations - $expectedWrites
        || file_get_contents($directory . '/counter') !== (string) $expectedWrites) {
        throw new RuntimeException('Incorrect mixed-mode stress result: ' . json_encode($state, JSON_THROW_ON_ERROR));
    }
    printf("STRESS PASS: %d clients, %d critical sections, %d writes, %d reads, max shared overlap %d, no incompatible overlap or lost updates\n",
        $workers, $workers * $iterations, $state['writes'], $state['reads'], $state['maxReaders']);
    printf("STRESS elapsed %.3f s, %.0f critical sections/s (includes observer and work)\n", $elapsed, $workers * $iterations / $elapsed);
} finally {
    foreach ($processes as [$process, $log]) {
        if (proc_get_status($process)['running']) { proc_terminate($process, 9); }
        proc_close($process);
    }
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir($directory);
}

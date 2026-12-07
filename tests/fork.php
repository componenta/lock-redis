<?php

declare(strict_types=1);

use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Lock\Redis\RedisScriptExecutorInterface;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/ReplyExecutor.php';
if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
    fwrite(STDERR, "SKIP: pcntl unavailable\n");
    exit(77);
}
$executor = new ReplyExecutor([1, 1, 1]);
$manager = new RedisLeaseManager($executor);
$lease = $manager->tryAcquireLease('key', 100);
$pid = pcntl_fork();
if ($pid === -1) {
    throw new RuntimeException('Cannot fork.');
}
if ($pid === 0) {
    foreach ([fn () => $manager->tryAcquireLease('other', 100), $lease->isHeld(...), $lease->release(...), fn () => $lease->renew(100)] as $op) {
        if (!caught($op) instanceof LockException) {
            exit(1);
        }
    }
    exit(count($executor->calls) === 1 ? 0 : 1);
}
if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0 || !$lease->isHeld() || !$lease->release()) {
    throw new RuntimeException('Inherited ownership isolation failed.');
}
echo "PASS inherited manager and handle reject all operations\n";
$executor = new class implements RedisScriptExecutorInterface {
    public ?int $child = null;
    public function execute(string $script, string $key, array $arguments, bool $mutating): mixed
    {
        $this->child = pcntl_fork();
        if ($this->child === -1) {
            throw new RuntimeException('Cannot fork.');
        }
        return 1;
    }
};
$manager = new RedisLeaseManager($executor);
try {
    $lease = $manager->tryAcquireLease('key', 100);
    if ($executor->child === 0) {
        exit(1);
    }
} catch (LockException $error) {
    if ($executor->child === 0) {
        exit(0);
    }
    throw $error;
}
if ($lease === null || $executor->child === null || pcntl_waitpid($executor->child, $status) !== $executor->child || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
    throw new RuntimeException('Fork during executor call failed.');
}
echo "PASS fork during executor callback cannot return an inherited grant\n";

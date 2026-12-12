<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;
use Componenta\Redis\Exception\RedisIndeterminateException;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/ReplyExecutor.php';
if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
    fwrite(STDERR, "SKIP: pcntl unavailable\n");
    exit(77);
}

function childPassed(int $pid): bool
{
    return pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
}

try {
    $executor = new ReplyExecutor([1, 1, 1]);
    $manager = new RedisLeaseManager($executor);
    $lease = $manager->tryAcquireLease('key', 100);
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Cannot fork.');
    }
    if ($pid === 0) {
        foreach ([fn () => $manager->tryAcquireLease('other', 100), $lease->isHeld(...), $lease->release(...), fn () => $lease->renew(100)] as $op) {
            if (caught($op)::class !== LockException::class) {
                exit(1);
            }
        }
        exit(count($executor->calls) === 1 ? 0 : 1);
    }
    if (!childPassed($pid) || !$lease->isHeld() || !$lease->release()) {
        throw new RuntimeException('Inherited ownership isolation failed.');
    }
    echo "PASS inherited manager and handle reject all operations\n";

    $failure = new RedisIndeterminateException('Unconfirmed renewal.');
    $executor = new ReplyExecutor([1, 1, 1, $failure]);
    $manager = new RedisLeaseManager($executor);
    $lost = $manager->tryAcquireLease('lost', 100);
    if (!$lost->release()) {
        throw new RuntimeException('Fixture release failed.');
    }
    $uncertain = $manager->tryAcquireLease('uncertain', 100);
    $error = caught(static fn () => $uncertain->renew(100));
    if ($error::class !== IndeterminateLockException::class || $error->getPrevious() !== $failure) {
        throw new RuntimeException('Fixture renewal did not preserve the error.');
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        throw new RuntimeException('Cannot fork.');
    }
    if ($pid === 0) {
        $operations = [static fn () => $manager->tryAcquireLease('', 0)];
        foreach ([$lost, $uncertain] as $handle) {
            $operations[] = $handle->isHeld(...);
            $operations[] = $handle->release(...);
            $operations[] = static fn () => $handle->renew(0);
        }
        foreach ($operations as $operation) {
            if (caught($operation)::class !== LockException::class) {
                exit(1);
            }
        }
        exit(count($executor->calls) === 4 ? 0 : 1);
    }
    if (!childPassed($pid) || $lost->isHeld() || caught($uncertain->isHeld(...))::class !== IndeterminateLockException::class) {
        throw new RuntimeException('Inherited terminal handle or invalid argument bypassed process isolation.');
    }
    echo "PASS inherited terminal handles and invalid requests respect process isolation\n";

    foreach (['acquire', 'held', 'renew', 'release'] as $target) {
        $executor = new class implements RedisScriptExecutorInterface {
            public bool $armed = false;
            public ?int $child = null;
            public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): string|int|array|null
            {
                if ($this->armed) {
                    $this->armed = false;
                    $this->child = pcntl_fork();
                    if ($this->child === -1) {
                        throw new RuntimeException('Cannot fork.');
                    }
                }
                return 1;
            }
        };
        $manager = new RedisLeaseManager($executor);
        $lease = $target === 'acquire' ? null : $manager->tryAcquireLease('key', 100);
        $executor->armed = true;
        try {
            $result = match ($target) {
                'acquire' => $manager->tryAcquireLease('key', 100) !== null,
                'held' => $lease->isHeld(),
                'renew' => $lease->renew(200),
                'release' => $lease->release(),
            };
            if ($executor->child === 0) {
                exit(1);
            }
        } catch (Throwable $error) {
            if ($executor->child === 0) {
                $expected = $target === 'held' ? LockException::class : IndeterminateLockException::class;
                exit($error::class === $expected ? 0 : 1);
            }
            throw $error;
        }
        if (!$result || $executor->child === null || !childPassed($executor->child)) {
            throw new RuntimeException("Fork during $target returned the wrong outcome.");
        }
        echo "PASS fork during $target preserves definite/indeterminate result classification\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL fork contract: $error\n");
    exit(1);
}

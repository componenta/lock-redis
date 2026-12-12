<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\Exception\RedisIndeterminateException;
use Componenta\Redis\Exception\RedisNotExecutedException;
use Componenta\Redis\Exception\RedisReadFailedException;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;

test('the lock manager accepts the common Redis contract without changing its wire key or script effect', function (): void {
    $transport = new class implements RedisScriptExecutorInterface {
        public array $requests = [];

        public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): int
        {
            $this->requests[] = [$script, $keys, $arguments, $effect];

            return 1;
        }
    };
    $manager = new RedisLeaseManager($transport, 'tenant');
    $lease = $manager->tryAcquireLease("\xff", 120);
    expect($lease)->not->toBeNull()
        ->and($lease->isHeld())->toBeTrue()
        ->and($lease->renew(150))->toBeTrue()
        ->and($lease->release())->toBeTrue();

    [$acquire, $held, $renew, $release] = $transport->requests;
    expect($acquire[0]->source)->toBe(file_get_contents(dirname(__DIR__) . '/resources/lease.lua'))
        ->and($acquire[0]->reservesTransportErrors)->toBeFalse()
        ->and(array_column($transport->requests, 1))->toBe(array_fill(0, 4, ['componenta:lock:v1:tenant:ff']))
        ->and(array_column($transport->requests, 3))->toBe([
            RedisOperationEffect::MayMutate, RedisOperationEffect::ReadOnly,
            RedisOperationEffect::MayMutate, RedisOperationEffect::MayMutate,
        ])
        ->and($acquire[2][0])->toBe('acquire')
        ->and($held[2])->toBe(['held', $acquire[2][1], '0'])
        ->and($renew[2])->toBe(['renew', $acquire[2][1], '150'])
        ->and($release[2])->toBe(['release', $acquire[2][1], '0']);
});

test('neutral transport errors become the correct Lock domain failure with the original cause', function (
    Throwable $failure,
    bool $read,
    string $expected,
): void {
    $transport = new class($failure, $read) implements RedisScriptExecutorInterface {
        private int $calls = 0;

        public function __construct(private Throwable $failure, private bool $read) {}

        public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): int
        {
            if (++$this->calls === 1 && $this->read) {
                return 1;
            }

            throw $this->failure;
        }
    };

    $manager = new RedisLeaseManager($transport);
    $caught = null;
    try {
        if ($read) {
            $manager->tryAcquireLease('key', 100)->isHeld();
        } else {
            $manager->tryAcquireLease('key', 100);
        }
    } catch (LockException $error) {
        $caught = $error;
    }

    expect($caught)->toBeInstanceOf($expected)
        ->and($caught::class)->toBe($expected)
        ->and($caught->getPrevious())->toBe($failure);
})->with([
    'definitely not executed' => [new RedisNotExecutedException('Not sent.'), false, LockException::class],
    'local acquisition refusal' => [new InvalidArgumentException('Operation configuration rejected before dispatch.'), false, LockException::class],
    'indeterminate mutation' => [new RedisIndeterminateException('Lost reply.'), false, IndeterminateLockException::class],
    'unexpected read failure on mutation' => [new RedisReadFailedException('Unexpected classification.'), false, IndeterminateLockException::class],
    'failed inspection' => [new RedisReadFailedException('Read failed.'), true, LockException::class],
    'definite inspection failure' => [new RedisNotExecutedException('Not sent.'), true, LockException::class],
    'local inspection refusal' => [new InvalidArgumentException('Operation configuration rejected before dispatch.'), true, LockException::class],
]);

test('a definite local Redis refusal leaves an acquired lease available for explicit recovery', function (string $operation): void {
    $failure = new InvalidArgumentException('Operation configuration rejected before dispatch.');
    $transport = new class($failure) implements RedisScriptExecutorInterface {
        public int $calls = 0;

        public function __construct(private readonly InvalidArgumentException $failure) {}

        public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): int
        {
            if (++$this->calls === 2) {
                throw $this->failure;
            }

            return 1;
        }
    };
    $lease = (new RedisLeaseManager($transport))->tryAcquireLease('key', 100);
    expect($lease)->not->toBeNull();

    $observed = null;
    try {
        $operation === 'renew' ? $lease->renew(150) : $lease->release();
    } catch (LockException $error) {
        $observed = $error;
    }

    expect($observed)->not->toBeNull()
        ->and($observed::class)->toBe(LockException::class)
        ->and($observed->getPrevious())->toBe($failure)
        ->and($transport->calls)->toBe(2)
        ->and($lease->isHeld())->toBeTrue()
        ->and($lease->renew(200))->toBeTrue()
        ->and($lease->release())->toBeTrue()
        ->and($lease->release())->toBeFalse()
        ->and($transport->calls)->toBe(5);
})->with(['renew', 'release']);

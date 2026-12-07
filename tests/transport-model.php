<?php

declare(strict_types=1);

use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\Redis\Transport\PhpRedisExecutor;

// An isolated external-driver double. This is not a phpredis integration test.
// Run with php -n if phpredis is loaded by the normal PHP configuration.
if (class_exists('Redis', false)) {
    fwrite(STDERR, "SKIP: run without the real Redis extension\n");
    exit(77);
}
if (!class_exists('Redis', false)) {
class Redis
{
    public const int ATOMIC = 0;
    public const int OPT_MAX_RETRIES = 1;
    public bool $connected = true;
    public int $mode = self::ATOMIC;
    public int $retries = 0;
    public float|false $timeout = 1.0;
    public ?Closure $onTimeout = null;
    public float $readTimeout = 1.0;
    public int $getterCalls = 0;
    public int $commandCalls = 0;
    public mixed $reply = 1;
    public int $received = 0;
    public ?int $replyBytes = null;
    public ?Closure $onBytes = null;

    public function isConnected(): bool { return $this->connected; }
    public function getMode(): int { return $this->mode; }
    public function getOption(int $option): mixed { return $this->retries; }
    public function getTimeout(): float|false
    {
        ++$this->getterCalls;
        // phpredis 6.2.0 calls redis_sock_server_open through this getter.
        $this->connected = true;
        if ($this->onTimeout !== null) { ($this->onTimeout)(); }
        return $this->timeout;
    }
    public function getReadTimeout(): float { ++$this->getterCalls; return $this->readTimeout; }
    public function getTransferredBytes(): array
    {
        if ($this->onBytes !== null) { ($this->onBytes)(); }
        return [0, $this->received];
    }
    public function rawCommand(string $command, mixed ...$arguments): mixed
    {
        ++$this->commandCalls;
        if ($this->reply instanceof Throwable) { throw $this->reply; }
        $this->received += $this->replyBytes ?? (is_int($this->reply) ? strlen((string) $this->reply) + 3 : 0);
        return $this->reply;
    }
}

}

require __DIR__ . '/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function rejection(Closure $operation): LockException
{
    try { $operation(); } catch (LockException $error) {
        check(!$error instanceof IndeterminateLockException, 'Expected a definite pre-dispatch failure.');
        return $error;
    }
    throw new RuntimeException('Invalid driver configuration was accepted.');
}

try {
    $client = new Redis();
    $client->connected = false;
    rejection(static fn () => new PhpRedisExecutor($client));
    check(!$client->connected && $client->getterCalls === 0 && $client->commandCalls === 0, 'Preflight opened a disconnected connection.');
    echo "PASS disconnected client is rejected before potentially connecting getters\n";
    
    foreach (['mode', 'retries'] as $setting) {
        $client = new Redis();
        $client->$setting = 1;
        rejection(static fn () => new PhpRedisExecutor($client));
        check($client->getterCalls === 0 && $client->commandCalls === 0, 'Unsafe mode or retry setting reached getters.');
    }
    echo "PASS mode and retry checks precede potentially connecting getters\n";
    
    foreach (['timeout', 'readTimeout'] as $setting) {
        foreach ([0.0, -1.0, 0.0000005, 0.000999, 2_147_483.0, INF, NAN] as $value) {
            $client = new Redis();
            $client->$setting = $value;
            rejection(static fn () => new PhpRedisExecutor($client));
            check($client->commandCalls === 0, 'Invalid timeout dispatched a command.');
        }
        foreach ([0.001, 2_147_482.0] as $value) {
            $client = new Redis();
            $client->$setting = $value;
            $executor = new PhpRedisExecutor($client);
            check($executor->execute('return 1', 'key', [], false) === 1 && $client->commandCalls === 1, 'Valid boundary rejected.');
        }
    }
    echo "PASS finite native timeout bounds\n";
    
    $client = new Redis();
    $executor = new PhpRedisExecutor($client);
    $client->connected = false;
    $before = $client->getterCalls;
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->getterCalls === $before && $client->commandCalls === 0, 'Disconnected execution opened the connection.');
    $client->connected = true;
    $client->readTimeout = 0.0000001;
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->commandCalls === 0, 'Unsafe reconfiguration dispatched a command.');
    echo "PASS preflight repeats before every operation\n";
    
    $client = new Redis();
    $executor = new PhpRedisExecutor($client);
    $client->reply = new RuntimeException('Response lost.');
    try {
        $executor->execute('return 1', 'key', [], true);
        throw new RuntimeException('Mutation failure was swallowed.');
    } catch (IndeterminateLockException) {
    }
    $client->reply = 1;
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->commandCalls === 1, 'An uncertain command was replayed.');
    echo "PASS failed transport is not reused or replayed\n";

    $client = new Redis();
    $executor = new PhpRedisExecutor($client);
    $client->onTimeout = static function () use ($client, $executor): void {
        $client->onTimeout = null;
        rejection(static fn () => $executor->execute('return 1', 'nested', [], true));
    };
    check($executor->execute('return 1', 'outer', [], true) === 1 && $client->commandCalls === 1,
        'Reentry during validation reached the driver.');
    check($executor->execute('return 1', 'next', [], false) === 1 && $client->commandCalls === 2,
        'Successful dispatch did not reset the execution guard.');
    echo "PASS reentry is rejected throughout validation and guard resets\n";

    $client = new Redis();
    $client->timeout = false;
    check(rejection(static fn () => new PhpRedisExecutor($client))->getPrevious() === null,
        'A false native timeout was not rejected as invalid configuration.');
    $client->timeout = 1.0;
    $executor = new PhpRedisExecutor($client);
    $client->onTimeout = static function () use ($client): void { $client->connected = false; };
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->commandCalls === 0, 'Connection changed during validation but dispatch was attempted.');
    echo "PASS invalid timeout and disconnect during validation fail before dispatch\n";

    $client = new Redis();
    $executor = new PhpRedisExecutor($client);
    $cause = new RuntimeException('Driver validation failure.');
    $client->onTimeout = static function () use ($cause): never { throw $cause; };
    check(rejection(static fn () => $executor->execute('return 1', 'key', [], true))->getPrevious() === $cause,
        'Unexpected driver validation error lost its cause.');
    $definite = new LockException('Definite validation failure.');
    $client->onTimeout = static function () use ($definite): never { throw $definite; };
    check(rejection(static fn () => $executor->execute('return 1', 'key', [], true)) === $definite,
        'Definite validation error was replaced.');
    check($client->commandCalls === 0, 'Failed validation dispatched a command.');
    $client->onTimeout = null;
    check($executor->execute('return 1', 'key', [], true) === 1, 'Validation failure stuck the execution guard.');
    echo "PASS driver validation errors preserve classification and cause\n";

    foreach ([false, true] as $mutating) {
        foreach ([2, 3, 5] as $length) {
            $client = new Redis();
            $client->replyBytes = $length;
            $executor = new PhpRedisExecutor($client);
            try {
                $executor->execute('return 1', 'key', [], $mutating);
                throw new RuntimeException('Incomplete or unexpected integer frame was accepted.');
            } catch (LockException $error) {
                check($error::class === ($mutating ? IndeterminateLockException::class : LockException::class),
                    'Wrong incomplete-frame classification.');
            }
            rejection(static fn () => $executor->execute('return 1', 'key', [], true));
            check($client->commandCalls === 1, 'Invalid frame permitted another dispatch.');
        }
    }
    $client = new Redis();
    $client->received = 100;
    $executor = new PhpRedisExecutor($client);
    foreach ([0, 1, 5, -12, 123] as $reply) {
        $client->reply = $reply;
        check($executor->execute('return 1', 'key', [], false) === $reply, 'Complete integer frame rejected.');
    }
    echo "PASS complete RESP integer framing is required for every confirmed result\n";

    $client = new Redis();
    $executor = new PhpRedisExecutor($client);
    $client->received = -1;
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->commandCalls === 0, 'Invalid pre-dispatch byte counter reached Redis.');
    $client->received = 100;
    $calls = 0;
    $client->onBytes = static function () use (&$calls, $client): void {
        if (++$calls === 2) { $client->received = 1; }
    };
    try {
        $executor->execute('return 1', 'key', [], true);
        throw new RuntimeException('Counter reset after dispatch accepted.');
    } catch (IndeterminateLockException) {
    }
    rejection(static fn () => $executor->execute('return 1', 'key', [], true));
    check($client->commandCalls === 1, 'Counter failure allowed replay.');
    echo "PASS invalid pre-dispatch counters and post-dispatch counter reset are distinguished\n";
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL transport-model contract: $error\n");
    exit(1);
}

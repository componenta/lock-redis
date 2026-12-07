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
    public float $timeout = 1.0;
    public float $readTimeout = 1.0;
    public int $getterCalls = 0;
    public int $commandCalls = 0;
    public mixed $reply = 1;

    public function isConnected(): bool { return $this->connected; }
    public function getMode(): int { return $this->mode; }
    public function getOption(int $option): mixed { return $this->retries; }
    public function getTimeout(): float
    {
        ++$this->getterCalls;
        // phpredis 6.2.0 calls redis_sock_server_open through this getter.
        $this->connected = true;
        return $this->timeout;
    }
    public function getReadTimeout(): float { ++$this->getterCalls; return $this->readTimeout; }
    public function rawCommand(string $command, mixed ...$arguments): mixed
    {
        ++$this->commandCalls;
        if ($this->reply instanceof Throwable) { throw $this->reply; }
        return $this->reply;
    }
}

}

require __DIR__ . '/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function rejection(Closure $operation): void
{
    try { $operation(); } catch (LockException $error) {
        check(!$error instanceof IndeterminateLockException, 'Expected a definite pre-dispatch failure.');
        return;
    }
    throw new RuntimeException('Invalid driver configuration was accepted.');
}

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

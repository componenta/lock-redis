<?php

declare(strict_types=1);

use Componenta\Redis\Exception\RedisIndeterminateException;
use Componenta\Redis\Exception\RedisNotExecutedException;
use Componenta\Redis\Exception\RedisReadFailedException;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutor;
use Componenta\Redis\Transport\PhpRedisExecutor;

require __DIR__ . '/bootstrap.php';

$portText = getenv('LOCK_REDIS_TEST_PORT');
if (!is_string($portText) || !ctype_digit($portText) || (int) $portText < 1 || (int) $portText > 65535
    || !extension_loaded('redis')) {
    throw new RuntimeException('Use phpredis and an explicit disposable loopback test port.');
}
$port = (int) $portText;

function transportClient(int $port): Redis
{
    $client = new Redis();
    if (!$client->connect('127.0.0.1', $port, 1.0, null, 0, 1.0)
        || !$client->setOption(Redis::OPT_MAX_RETRIES, 0)) {
        throw new RuntimeException('Cannot configure test connection.');
    }
    return $client;
}

/** @param class-string<Throwable> $expected */
function transportReject(string $expected, Closure $operation): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error::class !== $expected) {
            throw new RuntimeException('Wrong exception: ' . $error::class, previous: $error);
        }
        return;
    }
    throw new RuntimeException('Expected ' . $expected);
}

$client = transportClient($port);
try {
    $executor = new PhpRedisExecutor($client);
    foreach ([static fn () => clone $executor, static fn () => serialize($executor),
        static fn () => unserialize(sprintf('O:%d:"%s":0:{}', strlen(PhpRedisExecutor::class), PhpRedisExecutor::class),
            ['allowed_classes' => [PhpRedisExecutor::class]])] as $operation) {
        transportReject(LogicException::class, $operation);
    }
    if ((new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly) !== 1) {
        throw new RuntimeException('Ownership guard damaged valid transport.');
    }
    echo "PASS native executor rejects clone and serialization in both directions\n";

    if (!$client->setOption(Redis::OPT_MAX_RETRIES, 1)) {
        throw new RuntimeException('Cannot set retry fixture.');
    }
    transportReject(RedisNotExecutedException::class, static fn () => (new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly));
    if (!$client->setOption(Redis::OPT_MAX_RETRIES, 0)
        || !$client->setOption(Redis::OPT_READ_TIMEOUT, 0.0000005)) {
        throw new RuntimeException('Cannot configure timeout fixture.');
    }
    transportReject(RedisNotExecutedException::class, static fn () => (new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly));
    if (!$client->setOption(Redis::OPT_READ_TIMEOUT, 1.0)
        || (new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly) !== 1) {
        throw new RuntimeException('Corrected native configuration did not recover.');
    }
    echo "PASS native retry and timeout configuration checked on every dispatch\n";

    $client->close();
    transportReject(RedisNotExecutedException::class, static fn () => (new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly));
    transportReject(RedisNotExecutedException::class, static fn () => new PhpRedisExecutor($client));
    if ($client->isConnected()) {
        throw new RuntimeException('Preflight reopened the disconnected native client.');
    }
    echo "PASS disconnected native client is never implicitly reopened\n";
} finally {
    if ($client->isConnected()) { $client->close(); }
}

foreach ([false, true] as $mutating) {
    $client = transportClient($port);
    try {
        $executor = new PhpRedisExecutor($client);
        transportReject($mutating ? RedisIndeterminateException::class : RedisReadFailedException::class,
            static fn () => (new RedisScriptExecutor($executor))->executeScript(new RedisScript("return 'unexpected'"), ['unused'], [], $mutating ? RedisOperationEffect::MayMutate : RedisOperationEffect::ReadOnly));
        transportReject(RedisNotExecutedException::class, static fn () => (new RedisScriptExecutor($executor))->executeScript(new RedisScript('return 1'), ['unused'], [], RedisOperationEffect::ReadOnly));
    } finally {
        if ($client->isConnected()) { $client->close(); }
    }
}
echo "PASS malformed native reply makes transport unusable for subsequent dispatch\n";

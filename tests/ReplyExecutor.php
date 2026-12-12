<?php

declare(strict_types=1);

use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;

/** Controlled external Redis boundary; no claim about server behavior. */
final class ReplyExecutor implements RedisScriptExecutorInterface
{
    public array $calls = [];

    public function __construct(private array $replies) {}

    public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): string|int|array|null
    {
        $this->calls[] = ['key' => $keys[0], 'arguments' => $arguments, 'mutating' => $effect === RedisOperationEffect::MayMutate];
        if ($this->replies === []) {
            throw new LogicException('Unexpected Redis call.');
        }
        $reply = array_shift($this->replies);
        if ($reply instanceof Throwable) {
            throw $reply;
        }
        return $reply;
    }
}

function caught(Closure $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        return $error;
    }
    throw new RuntimeException('Expected an exception.');
}

<?php

declare(strict_types=1);

use Componenta\Lock\Redis\RedisScriptExecutorInterface;

/** Controlled external Redis boundary; no claim about server behavior. */
final class ReplyExecutor implements RedisScriptExecutorInterface
{
    public array $calls = [];

    public function __construct(private array $replies) {}

    public function execute(string $script, string $key, array $arguments, bool $mutating): mixed
    {
        $this->calls[] = ['key' => $key, 'arguments' => $arguments, 'mutating' => $mutating];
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

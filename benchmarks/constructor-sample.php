<?php

declare(strict_types=1);

use Componenta\Lock\Redis\RedisLeaseManager;
use Componenta\Redis\RedisOperationEffect;
use Componenta\Redis\RedisScript;
use Componenta\Redis\RedisScriptExecutorInterface;

if (PHP_SAPI !== 'cli' || count($argv) !== 6) {
    throw new InvalidArgumentException('Expected source root, Composer autoload file, timing|memory, default|prepared and count.');
}
[, $sourceRoot, $autoload, $mode, $profile, $count] = $argv;
$sourceRoot = realpath($sourceRoot);
$autoload = realpath($autoload);
if ($sourceRoot === false || $autoload === false || !is_file($autoload)
    || !is_file($sourceRoot . '/src/RedisLeaseManager.php')
    || !is_file($sourceRoot . '/src/Internal/RedisLease.php')
    || !is_file($sourceRoot . '/resources/lease.lua')
    || !in_array($mode, ['timing', 'memory'], true)
    || !in_array($profile, ['default', 'prepared'], true)
    || preg_match('/\A[0-9]+\z/', $count) !== 1
    || ($mode === 'timing' && ((int) $count < 100 || (int) $count > 20000))
    || ($mode === 'memory' && !in_array((int) $count, [1, 64, 256, 512], true))) {
    throw new InvalidArgumentException('Use complete package source and a bounded constructor sample.');
}
$count = (int) $count;
$prefix = 'Componenta\\Lock\\Redis\\';
$assertNoAdapter = static function () use ($prefix): void {
    foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $declared) {
        if (strncasecmp($declared, $prefix, strlen($prefix)) === 0) {
            throw new LogicException('Adapter source was loaded before the benchmark selected its revision.');
        }
    }
};
$assertNoAdapter();
(static function (string $file): void {
    require $file;
})($autoload);
$assertNoAdapter();

$src = $sourceRoot . '/src';
$map = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isLink()) {
        throw new LogicException('Selected adapter source must not contain symbolic links.');
    }
    if ($file->isFile() && $file->getExtension() === 'php') {
        $class = $prefix . str_replace(DIRECTORY_SEPARATOR, '\\', substr($file->getPathname(), strlen($src) + 1, -4));
        $key = strtolower($class);
        if (isset($map[$key])) {
            throw new LogicException('Duplicate adapter source mapping.');
        }
        $map[$key] = $file->getPathname();
    }
}
$isDeclared = static fn (string $class): bool => class_exists($class, false)
    || interface_exists($class, false) || trait_exists($class, false);

// Every adapter request belongs to this selected tree. Missing mappings or a
// file that fails to declare the requested symbol cannot reach Composer fallback.
spl_autoload_register(static function (string $class) use ($prefix, $map, $isDeclared): void {
    if (strncasecmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $path = $map[strtolower($class)] ?? null;
    if ($path === null) {
        throw new LogicException('Selected adapter source is incomplete for ' . $class . '.');
    }
    require_once $path;
    if (!$isDeclared($class)) {
        throw new LogicException('Mapped adapter file did not declare ' . $class . '.');
    }
    $definitionFile = (new ReflectionClass($class))->getFileName();
    if ($definitionFile === false || realpath($definitionFile) !== realpath($path)) {
        throw new LogicException('Adapter definition did not originate from its selected source file.');
    }
}, prepend: true);

// Parse definitions before timing. No manager is constructed here, and these
// definitions do not execute the packaged Lua or load it into a manager cache.
$classes = [
    RedisLeaseManager::class,
    Componenta\Lock\Redis\Internal\RedisLease::class,
    Componenta\Lock\LeaseManagerInterface::class,
    Componenta\Lock\LeaseInterface::class,
    Componenta\Lock\LockMode::class,
    Componenta\Lock\LockException::class,
    Componenta\Lock\CapacityException::class,
    Componenta\Lock\IndeterminateLockException::class,
    Componenta\Redis\RedisKeyspace::class,
    RedisScript::class,
    RedisScriptExecutorInterface::class,
    RedisOperationEffect::class,
];
$definitions = [];
foreach ($classes as $class) {
    if (!class_exists($class) && !interface_exists($class)) {
        throw new LogicException('Unable to load benchmark definition ' . $class . '.');
    }
    $file = (new ReflectionClass($class))->getFileName();
    $path = $file === false ? false : realpath($file);
    if ($path === false) {
        throw new LogicException('Benchmark definition has no physical source file.');
    }
    $definitions[$class] = ['file' => $path, 'sha256' => hash_file('sha256', $path)];
}

$executor = new class implements RedisScriptExecutorInterface {
    public function executeScript(RedisScript $script, array $keys, array $arguments, RedisOperationEffect $effect): string|int|array|null
    {
        throw new LogicException('Constructor reached the external execution boundary.');
    }
};
$namespaces = [];
for ($i = 0; $i < 16; ++$i) {
    $namespaces[] = 'constructor.scope' . $i;
}
$runtime = [
    'php' => PHP_VERSION,
    'php_binary' => PHP_BINARY,
    'sapi' => PHP_SAPI,
    'integer_bytes' => PHP_INT_SIZE,
    'zts' => PHP_ZTS,
    'opcache_version' => phpversion('Zend OPcache'),
    'opcache_enable_cli' => ini_get('opcache.enable_cli'),
    'jit' => ini_get('opcache.jit'),
    'jit_buffer_size' => ini_get('opcache.jit_buffer_size'),
    'pcov_version' => phpversion('pcov'),
    'pcov_enabled' => ini_get('pcov.enabled'),
    'xdebug_version' => phpversion('xdebug'),
    'xdebug_mode' => ini_get('xdebug.mode'),
    'xdebug_mode_environment' => getenv('XDEBUG_MODE'),
    'memory_limit' => ini_get('memory_limit'),
];

if ($mode === 'timing') {
    $firstArguments = $profile === 'default' ? [] : [$namespaces[0]];
    $start = hrtime(true);
    $first = new RedisLeaseManager($executor, ...$firstArguments);
    $firstNanoseconds = hrtime(true) - $start;
    unset($first);

    for ($i = 0; $i < 100; ++$i) {
        $instance = $profile === 'default'
            ? new RedisLeaseManager($executor)
            : new RedisLeaseManager($executor, $namespaces[$i % 16]);
    }
    unset($instance);
    $start = hrtime(true);
    if ($profile === 'default') {
        for ($i = 0; $i < $count; ++$i) {
            $instance = new RedisLeaseManager($executor);
        }
    } else {
        for ($i = 0; $i < $count; ++$i) {
            $instance = new RedisLeaseManager($executor, $namespaces[$i % 16]);
        }
    }
    $elapsed = hrtime(true) - $start;
    unset($instance);
    $result = [
        'first_construction_ns' => $firstNanoseconds,
        'warmup_constructions_after_first' => 100,
        'iterations' => $count,
        'elapsed_ns' => $elapsed,
        'ns_per_instance' => $elapsed / $count,
    ];
} else {
    gc_collect_cycles();
    $initial = memory_get_usage(false);
    $warmup = $profile === 'default'
        ? new RedisLeaseManager($executor)
        : new RedisLeaseManager($executor, $namespaces[0]);
    unset($warmup);
    gc_collect_cycles();
    $before = memory_get_usage(false);
    $instances = [];
    for ($i = 0; $i < $count; ++$i) {
        $instances[] = $profile === 'default'
            ? new RedisLeaseManager($executor)
            : new RedisLeaseManager($executor, $namespaces[$i % 16]);
    }
    $after = memory_get_usage(false);
    $instances = [];
    gc_collect_cycles();
    $released = memory_get_usage(false);
    $result = [
        'retained_managers' => $count,
        'warmup_retained_bytes' => $before - $initial,
        'retained_increment_bytes' => $after - $before,
        'retained_total_including_warmup_bytes' => $after - $initial,
        'after_release_increment_bytes' => $released - $before,
        'after_release_total_including_warmup_bytes' => $released - $initial,
        'absolute_php_allocations' => [
            'initial' => $initial, 'after_warmup' => $before,
            'retained' => $after, 'after_release' => $released,
        ],
        'memory_metric' => 'memory_get_usage(false); not RSS',
    ];
}

foreach ($definitions as $definition) {
    if (hash_file('sha256', $definition['file']) !== $definition['sha256']) {
        throw new LogicException('Loaded definition source changed during the sample.');
    }
}
echo json_encode([
    'source' => $sourceRoot, 'autoload' => $autoload, 'mode' => $mode,
    'profile' => $profile, 'runtime' => $runtime,
    'loaded_definitions' => $definitions, 'result' => $result,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";

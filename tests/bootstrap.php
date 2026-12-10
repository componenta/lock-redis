<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
    return;
}
$core = getenv('COMPONENTA_LOCK_SRC');
if (!is_string($core) || $core === '') {
    throw new RuntimeException('Set COMPONENTA_LOCK_SRC to the actual componenta/lock source directory.');
}
$clock = getenv('COMPONENTA_CLOCK_SRC');
if (!is_string($clock) || $clock === '' || !is_file($clock . '/MonotonicReading.php')) {
    throw new RuntimeException('Set COMPONENTA_CLOCK_SRC to the actual componenta/clock source directory.');
}
spl_autoload_register(static function (string $class) use ($root, $core, $clock): void {
    foreach (['Componenta\\Lock\\Redis\\' => $root . '/src', 'Componenta\\Lock\\' => $core, 'Componenta\\Clock\\' => $clock] as $prefix => $source) {
        if (str_starts_with($class, $prefix)) {
            $path = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
});

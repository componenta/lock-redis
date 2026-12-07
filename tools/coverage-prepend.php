<?php

declare(strict_types=1);

// Test-only instrumentation; enabled through a temporary CLI ini file in CI.
$directory = getenv('LOCK_COVERAGE_DIRECTORY');
if (!is_string($directory) || !is_dir($directory) || !function_exists('xdebug_start_code_coverage')) {
    throw new RuntimeException('An isolated coverage directory and Xdebug coverage mode are required.');
}
$source = realpath(dirname(__DIR__) . '/src');
if ($source === false) {
    throw new RuntimeException('Cannot find production source.');
}
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$source . DIRECTORY_SEPARATOR]);
xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);
register_shutdown_function(static function () use ($directory, $source): void {
    // The prepend file itself is compiled before the filter is installed.
    // Keep only production source paths; never omit individual source lines.
    $coverage = array_filter(xdebug_get_code_coverage(), static fn (string $file): bool => str_starts_with($file, $source . DIRECTORY_SEPARATOR), ARRAY_FILTER_USE_KEY);
    $file = tempnam($directory, 'hits-');
    if ($file === false) {
        throw new RuntimeException('Cannot allocate coverage result.');
    }
    $json = json_encode((object) $coverage, JSON_THROW_ON_ERROR);
    if (file_put_contents($file, $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write coverage result.');
    }
});

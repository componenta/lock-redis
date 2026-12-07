<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
$cases = require __DIR__ . '/cases.php';
$failed = 0;
foreach ($cases as $name => $case) {
    try {
        $case(static function (mixed $expected, mixed $actual): void {
            if ($expected !== $actual) {
                throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
            }
        });
        echo "PASS $name\n";
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: $error\n");
    }
}
printf("%d cases, %d failures\n", count($cases), $failed);
exit($failed === 0 && $cases !== [] ? 0 : 1);

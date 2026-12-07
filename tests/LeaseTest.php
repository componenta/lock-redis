<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

foreach (require __DIR__ . '/cases.php' as $name => $case) {
    test($name, static function () use ($case): void {
        $case(static function (mixed $expected, mixed $actual): void {
            Assert::assertSame($expected, $actual);
        });
    });
}

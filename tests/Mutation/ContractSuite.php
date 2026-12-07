<?php

declare(strict_types=1);

namespace Componenta\Lock\Redis\Tests\Mutation;

use PHPUnit\Framework\TestCase;

/** Generate the AST mutants against the existing portable contracts. */
final class ContractSuite extends TestCase
{
    public function testContracts(): void
    {
        $cases = require dirname(__DIR__) . '/cases.php';
        self::assertNotEmpty($cases);
        foreach ($cases as $case) {
            $case(static function (mixed $expected, mixed $actual): void {
                self::assertSame($expected, $actual);
            });
        }
    }
}

<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\InterfaceSignatureReader;
use PHPUnit\Framework\TestCase;

interface ScopeWrite
{
    public function save(int $first, string &$label, int $last, int ...$ids): void;
}

final class MethodScopeTest extends TestCase
{
    public function testSharedRolesAndIndependentTemporariesRespectAllPriorAllocations(): void
    {
        $scope = new MethodScope(['sql', '_sql', '__sql', '__arg1']);
        self::assertSame('$___sql', $scope->local('sql'));
        self::assertSame('$____sql', $scope->local('_sql'));
        self::assertSame('$_____sql', $scope->fresh('sql'));
        self::assertSame('$___sql', $scope->local('sql'));
        self::assertSame('$___arg1', $scope->fresh('__arg1'));
        self::assertSame('$SQL', $scope->local('SQL'));
        self::assertSame('$sql', (new MethodScope())->local('sql'));
    }

    public function testComputedReferencesKeepEvaluationOrderAndForwardVariadicInputs(): void
    {
        $statement = new StatementIr(StatementIr::KIND_INSERT, 'save', '');
        $statement->setMethodSignature((new InterfaceSignatureReader())->read(ScopeWrite::class)->methods['save']);
        $parameters = new StatementParameters($statement);
        [$setup, $arguments] = $parameters->graphArguments(
            new MethodScope(['__arg_label', 'keys']),
            ['ids' => '$keys'],
            ['first' => '$e->first()', 'label' => '$e->label()', 'last' => '$e->last()'],
        );
        self::assertSame(['$__arg_first = $e->first();', '$___arg_label = $e->label();'], $setup);
        self::assertSame('$__arg_first, $___arg_label, $e->last(), ...$keys', $arguments);
        self::assertSame('$first, $label, $last, ...$ids', $parameters->arguments);
    }
}

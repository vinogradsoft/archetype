<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\Ir\StatementIr;

/** @internal SELECTs returning values or raw rows, including nullable results. */
final readonly class ScalarSelectRenderer
{
    public function __construct(private GeneratorContext $context) {}

    public function render(
        StatementIr $statement,
        StatementParameters $parameters,
        string $returnDecl,
        bool $isStream,
    ): string {
        $methodName = $statement->getId();
        $signature = $parameters->declaration;
        $args = $parameters->arguments;
        $returnType = $statement->getReturnType() ?? 'mixed';
        $returnAllowsNull = $statement->returnAllowsNull();
        $resultType = $statement->getSelectResultType() ?? 'mixed';

        if ($returnType === 'void') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->dataAccess->{$methodName}({$args});
        return;
    }
PHP;
        }

        $scope = $isStream ? new MethodScope() : $parameters->scope();
        $data = $isStream ? $scope->local('data') : $scope->fresh('data');
        $value = $scope->fresh('value');
        $castExpr = $this->context->renderScalarCastExpr($value, $resultType);
        if ($isStream) {
            $nullValueBlock = $returnAllowsNull
                ? "                if ({$value} === null) {\n                    yield null;\n                    continue;\n                }"
                : "                if ({$value} === null) {\n                    throw new \\RuntimeException('Null value returned for {$methodName}');\n                }";
            $loop = <<<PHP
            foreach ({$data} as {$value}) {
{$nullValueBlock}
                yield {$castExpr};
            }
PHP;
            return StreamMethodRenderer::render(
                $scope,
                "    public function {$methodName}({$signature}){$returnDecl}\n    {",
                "\$this->dataAccess->{$methodName}({$args})",
                $loop,
            );
        }

        $isCollection = $returnType === 'array' || $returnType === 'iterable';
        if ($resultType === 'array' && $returnType === 'mixed') {
            $isCollection = true;
        }
        $row = $scope->fresh('row');
        if ($isCollection) {
            if ($resultType === 'array') {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->dataAccess->{$methodName}({$args});
    }
PHP;
            }
            $items = $scope->fresh('items');
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        {$data} = \$this->dataAccess->{$methodName}({$args});
        {$items} = [];
        foreach ({$data} as {$row}) {
            {$value} = is_array({$row}) ? reset({$row}) : {$row};
            if ({$value} === null) {
                {$items}[] = null;
                continue;
            }
            {$items}[] = {$castExpr};
        }
        return {$items};
    }
PHP;
        }

        $nullBlock = $returnAllowsNull
            ? "        if ({$row} === null) {\n            return null;\n        }"
            : "        if ({$row} === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";

        if ($resultType === 'array') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        {$data} = \$this->dataAccess->{$methodName}({$args});
        {$row} = {$data}[0] ?? null;
{$nullBlock}
        return {$row};
    }
PHP;
        }

        $nullValueBlock = $returnAllowsNull
            ? "        if ({$value} === null) {\n            return null;\n        }"
            : "        if ({$value} === null) {\n            throw new \\RuntimeException('Null value returned for {$methodName}');\n        }";

        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        {$data} = \$this->dataAccess->{$methodName}({$args});
        {$row} = {$data}[0] ?? null;
{$nullBlock}
        {$value} = is_array({$row}) ? reset({$row}) : {$row};
{$nullValueBlock}
        return {$castExpr};
    }
PHP;
    }
}

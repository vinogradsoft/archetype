<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\MapperIr;

final class CriteriaGenerator
{
    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function render(MapperIr $mapper): array
    {
        $files = [];
        foreach ($mapper->getCriteriaList() as $criteria) {
            $class = $mapper->getNamespace() . '\\' . $criteria->getId();
            $files[$this->context->psr0Path($class)] = $this->renderCriteria($criteria, $class);
        }
        return $files;
    }

    private function renderCriteria(CriteriaIr $criteria, string $classFqcn): string
    {
        $namespace = $this->context->namespaceOf($classFqcn);
        $class = $this->context->classNameOf($classFqcn);

        $methods = [];
        foreach ($criteria->getFields() as $field) {
            $fieldName = $field->getName();
            $column = $field->getColumn();
            foreach ($field->getOps() as $op) {
                $methods[] = $this->renderFieldMethod($fieldName, $column, $op);
            }
        }
        foreach ($criteria->getSorts() as $sort) {
            $methods[] = $this->renderSortMethod($sort->getName(), $sort->getColumn(), 'ASC');
            $methods[] = $this->renderSortMethod($sort->getName(), $sort->getColumn(), 'DESC');
        }

        $methods[] = $this->renderLimitMethod();
        $methods[] = $this->renderOffsetMethod();
        $methods[] = $this->renderApplyMethod();

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        return <<<PHP
<?php
declare(strict_types=1);

namespace {$namespace};

final class {$class}
{
    /** @var array<int, array{column:string, op:string, values:array}> */
    private array \$conditions = [];
    /** @var array<int, array{column:string, dir:string}> */
    private array \$orders = [];
    private ?int \$limit = null;
    private ?int \$offset = null;

{$body}
}
PHP;
    }

    private function renderFieldMethod(string $fieldName, string $column, string $op): string
    {
        $methodSuffix = $this->context->studly($fieldName);
        $opSuffix = $this->context->studly($op);
        $methodName = "where{$methodSuffix}{$opSuffix}";
        $columnExpr = var_export($column, true);

        if ($op === 'isNull' || $op === 'isNotNull') {
            return <<<PHP
    public function {$methodName}(): self
    {
        \$this->conditions[] = ['column' => {$columnExpr}, 'op' => '{$op}', 'values' => []];
        return \$this;
    }
PHP;
        }

        if ($op === 'between') {
            return <<<PHP
    public function {$methodName}(mixed \$from, mixed \$to): self
    {
        \$this->conditions[] = ['column' => {$columnExpr}, 'op' => '{$op}', 'values' => [\$from, \$to]];
        return \$this;
    }
PHP;
        }

        if ($op === 'in') {
            return <<<PHP
    public function {$methodName}(array \$values): self
    {
        \$this->conditions[] = ['column' => {$columnExpr}, 'op' => '{$op}', 'values' => \$values];
        return \$this;
    }
PHP;
        }

        return <<<PHP
    public function {$methodName}(mixed \$value): self
    {
        \$this->conditions[] = ['column' => {$columnExpr}, 'op' => '{$op}', 'values' => [\$value]];
        return \$this;
    }
PHP;
    }

    private function renderSortMethod(string $name, string $column, string $dir): string
    {
        $methodSuffix = $this->context->studly($name);
        $dirSuffix = $dir === 'ASC' ? 'Asc' : 'Desc';
        $methodName = "orderBy{$methodSuffix}{$dirSuffix}";
        $columnExpr = var_export($column, true);
        $dirExpr = var_export($dir, true);

        return <<<PHP
    public function {$methodName}(): self
    {
        \$this->orders[] = ['column' => {$columnExpr}, 'dir' => {$dirExpr}];
        return \$this;
    }
PHP;
    }

    private function renderLimitMethod(): string
    {
        return <<<PHP
    public function limit(int \$limit): self
    {
        \$this->limit = max(0, \$limit);
        return \$this;
    }
PHP;
    }

    private function renderOffsetMethod(): string
    {
        return <<<PHP
    public function offset(int \$offset): self
    {
        \$this->offset = max(0, \$offset);
        return \$this;
    }
PHP;
    }

    private function renderApplyMethod(): string
    {
        return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null): array
    {
        \$bind = \$bind ?? [];
        \$clauses = [];
        \$counter = 0;

        foreach (\$this->conditions as \$cond) {
            \$op = \$cond['op'];
            \$column = \$cond['column'];
            \$values = \$cond['values'];

            if (\$op === 'isNull') {
                \$clauses[] = "\{\$column} IS NULL";
                continue;
            }
            if (\$op === 'isNotNull') {
                \$clauses[] = "\{\$column} IS NOT NULL";
                continue;
            }
            if (\$op === 'in') {
                if (\$values === []) {
                    \$clauses[] = '1=0';
                    continue;
                }
                \$placeholders = [];
                foreach (\$values as \$value) {
                    \$counter++;
                    \$param = \$this->nextParamName(\$bind, \$counter);
                    \$bind[\$param] = \$value;
                    \$placeholders[] = ':' . \$param;
                }
                \$clauses[] = "\{\$column} IN (" . implode(', ', \$placeholders) . ')';
                continue;
            }
            if (\$op === 'between') {
                \$counter++;
                \$fromParam = \$this->nextParamName(\$bind, \$counter);
                \$bind[\$fromParam] = \$values[0] ?? null;
                \$counter++;
                \$toParam = \$this->nextParamName(\$bind, \$counter);
                \$bind[\$toParam] = \$values[1] ?? null;
                \$clauses[] = "\{\$column} BETWEEN :{\$fromParam} AND :{\$toParam}";
                continue;
            }

            \$counter++;
            \$param = \$this->nextParamName(\$bind, \$counter);
            \$bind[\$param] = \$values[0] ?? null;
            \$operator = match (\$op) {
                'eq' => '=',
                'ne' => '<>',
                'gt' => '>',
                'gte' => '>=',
                'lt' => '<',
                'lte' => '<=',
                'like' => 'LIKE',
                default => throw new \\RuntimeException('Unsupported criteria op: ' . \$op),
            };
            \$clauses[] = "\{\$column} {\$operator} :{\$param}";
        }

        if (\$clauses !== []) {
            \$sql = \$this->appendWhere(\$sql, \$clauses);
        }
        if (\$this->orders !== []) {
            \$sql = \$this->appendOrder(\$sql, \$this->orders);
        }
        if (\$this->limit !== null) {
            \$sql = \$this->appendLimit(\$sql, \$this->limit);
        }
        if (\$this->offset !== null) {
            \$sql = \$this->appendOffset(\$sql, \$this->offset);
        }

        return ['sql' => \$sql, 'bind' => \$bind];
    }

    private function appendWhere(string \$sql, array \$clauses): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(
            \$sql,
            implode(' AND ', \$clauses)
        );
    }

    private function appendOrder(string \$sql, array \$orders): string
    {
        \$parts = [];
        foreach (\$orders as \$order) {
            \$parts[] = \$order['column'] . ' ' . \$order['dir'];
        }
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses(\$sql, \$parts);
    }

    private function appendLimit(string \$sql, int \$limit): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause(\$sql, \$limit);
    }

    private function appendOffset(string \$sql, int \$offset): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause(\$sql, \$offset);
    }

    private function nextParamName(array \$bind, int \$index): string
    {
        \$base = '__crit' . \$index;
        if (!array_key_exists(\$base, \$bind)) {
            return \$base;
        }
        \$suffix = 1;
        while (array_key_exists(\$base . '_' . \$suffix, \$bind)) {
            \$suffix++;
        }
        return \$base . '_' . \$suffix;
    }
PHP;
    }
}

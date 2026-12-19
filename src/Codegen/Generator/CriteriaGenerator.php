<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\MapperIr;

final class CriteriaGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function render(MapperIr $mapper): array
    {
        $pages = [];
        foreach ($mapper->getStatements() as $statement) {
            $page = $mapper->getCriteriaPage($statement);
            if ($page !== null) {
                $pages[$statement->getCriteriaId()][$page->getId()] = true;
            }
        }

        $files = [];
        foreach ($mapper->getCriteriaList() as $criteria) {
            $class = $mapper->getNamespace() . '\\' . $criteria->getId();
            $canPage = !$mapper->hasJoinedCollection($criteria->getResultMapId());
            $files[$this->context->psr0Path($class)] = $this->renderCriteria(
                $criteria,
                $class,
                $canPage,
                implode('|', array_keys($pages[$criteria->getId()] ?? []))
            );
        }
        return $files;
    }

    private function renderCriteria(CriteriaIr $criteria, string $classFqcn, bool $canPage, string $pageTypes): string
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

        $bounds = '';
        if ($canPage) {
            $bounds = <<<'PHP'

    private ?int $limit = null;
    private ?int $offset = null;
PHP;
            $methods[] = $this->renderLimitMethod();
            $methods[] = $this->renderOffsetMethod();
        }
        $methods[] = $this->renderApplyMethod($canPage, $pageTypes);

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        $body = <<<PHP
    /** @var array<int, array{column:string, op:string, values:array}> */
    private array \$conditions = [];
    /** @var list<string> */
    private array \$orders = [];{$bounds}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body);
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
        $order = var_export($column . ' ' . $dir, true);

        return <<<PHP
    public function {$methodName}(): self
    {
        \$this->orders[] = {$order};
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

    private function renderApplyMethod(bool $canPage, string $pageTypes): string
    {
        $argument = '';
        $combined = '';
        if ($pageTypes !== '') {
            $argument = ', ' . $pageTypes . '|null $pagination = null';
            // Resolve both bounds before emitting SQL. A standalone OFFSET needs a synthetic LIMIT.
            $combined = <<<'PHP'

        if ($pagination !== null) {
            if ($this->limit !== null || $this->offset !== null) {
                $pagination = clone $pagination;
                if ($this->limit !== null) {
                    $pagination->limit($this->limit);
                }
                if ($this->offset !== null) {
                    $pagination->offset($this->offset);
                }
            }
            return $pagination->apply($sql, $bind, $dialect);
        }
PHP;
        }
        $bounds = $canPage ? <<<PHP

        if (\$this->limit !== null) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause(\$sql, \$this->limit, \$dialect);
        }
        if (\$this->offset !== null) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause(\$sql, \$this->offset, \$dialect);
        }
PHP : '';

        return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null{$argument}, string \$dialect = 'portable'): array
    {
        \$bind = \$bind ?? [];
        \$clauses = [];
        \$counter = 0;

        foreach (\$this->conditions as \$cond) {
            \$op = \$cond['op'];
            \$column = \$cond['column'];
            \$values = \$cond['values'];

            if (\$op === 'isNull') {
                \$clauses[] = "{\$column} IS NULL";
                continue;
            }
            if (\$op === 'isNotNull') {
                \$clauses[] = "{\$column} IS NOT NULL";
                continue;
            }
            if (\$op === 'in') {
                if (\$values === []) {
                    \$clauses[] = '1=0';
                    continue;
                }
                \$placeholders = [];
                foreach (\$values as \$value) {
                    \$param = \\Archetype\\Codegen\\Runtime\\SqlHelper::availableParamName('__crit' . ++\$counter, \$bind);
                    \$bind[\$param] = \$value;
                    \$placeholders[] = ':' . \$param;
                }
                \$clauses[] = "{\$column} IN (" . implode(', ', \$placeholders) . ')';
                continue;
            }
            if (\$op === 'between') {
                \$fromParam = \\Archetype\\Codegen\\Runtime\\SqlHelper::availableParamName('__crit' . ++\$counter, \$bind);
                \$bind[\$fromParam] = \$values[0] ?? null;
                \$toParam = \\Archetype\\Codegen\\Runtime\\SqlHelper::availableParamName('__crit' . ++\$counter, \$bind);
                \$bind[\$toParam] = \$values[1] ?? null;
                \$clauses[] = "{\$column} BETWEEN :{\$fromParam} AND :{\$toParam}";
                continue;
            }

            \$param = \\Archetype\\Codegen\\Runtime\\SqlHelper::availableParamName('__crit' . ++\$counter, \$bind);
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
            \$clauses[] = "{\$column} {\$operator} :{\$param}";
        }

        if (\$clauses !== []) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, implode(' AND ', \$clauses), \$dialect);
        }
        if (\$this->orders !== []) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses(\$sql, \$this->orders, \$dialect);
        }{$combined}{$bounds}

        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
    }
}

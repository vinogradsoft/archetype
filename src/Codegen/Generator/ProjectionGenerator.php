<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ProjectionIr;

final class ProjectionGenerator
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
        foreach ($mapper->getProjectionList() as $projection) {
            $class = $mapper->getNamespace() . '\\' . $projection->getId();
            $files[$this->context->psr0Path($class)] = $this->renderProjection($projection, $class);
        }
        return $files;
    }

    private function renderProjection(ProjectionIr $projection, string $classFqcn): string
    {
        $namespace = $this->context->namespaceOf($classFqcn);
        $class = $this->context->classNameOf($classFqcn);

        $methods = [];
        foreach ($projection->getFields() as $field) {
            $methods[] = $this->renderSelectFieldMethod($field->getName());
            $methods[] = $this->renderGroupByMethod($field->getName());
        }
        foreach ($projection->getAggregates() as $aggregate) {
            $methods[] = $this->renderSelectAggregateMethod($aggregate->getName());
        }

        $methods[] = $this->renderApplyMethod($projection);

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
    /** @var array<string, bool> */
    private array \$fields = [];
    /** @var array<string, bool> */
    private array \$aggregates = [];
    /** @var array<string, bool> */
    private array \$groups = [];

{$body}
}
PHP;
    }

    private function renderSelectFieldMethod(string $name): string
    {
        $suffix = $this->context->studly($name);
        $methodName = "select{$suffix}";
        $key = var_export($name, true);

        return <<<PHP
    public function {$methodName}(): self
    {
        \$this->fields[{$key}] = true;
        return \$this;
    }
PHP;
    }

    private function renderSelectAggregateMethod(string $name): string
    {
        $suffix = $this->context->studly($name);
        $methodName = "select{$suffix}";
        $key = var_export($name, true);

        return <<<PHP
    public function {$methodName}(): self
    {
        \$this->aggregates[{$key}] = true;
        return \$this;
    }
PHP;
    }

    private function renderGroupByMethod(string $name): string
    {
        $suffix = $this->context->studly($name);
        $methodName = "groupBy{$suffix}";
        $key = var_export($name, true);

        return <<<PHP
    public function {$methodName}(): self
    {
        \$this->groups[{$key}] = true;
        return \$this;
    }
PHP;
    }

    private function renderApplyMethod(ProjectionIr $projection): string
    {
        $selectLines = [];
        foreach ($projection->getFields() as $field) {
            $name = $field->getName();
            $column = $field->getColumn();
            $nameKey = var_export($name, true);
            $expr = var_export($column, true);
            $selectLines[] = "if (isset(\$this->fields[{$nameKey}])) { \$select[] = {$expr} . ' AS ' . {$nameKey}; }";
        }
        foreach ($projection->getAggregates() as $aggregate) {
            $name = $aggregate->getName();
            $func = strtoupper($aggregate->getFunction());
            $column = $aggregate->getColumn();
            $nameKey = var_export($name, true);
            $expr = var_export($column, true);
            $selectLines[] = "if (isset(\$this->aggregates[{$nameKey}])) { \$select[] = '{$func}(' . {$expr} . ') AS ' . {$nameKey}; }";
        }
        $groupLines = [];
        foreach ($projection->getFields() as $field) {
            $name = $field->getName();
            $column = $field->getColumn();
            $nameKey = var_export($name, true);
            $expr = var_export($column, true);
            $groupLines[] = "if (isset(\$this->groups[{$nameKey}])) { \$group[] = {$expr}; }";
        }

        $selectBlock = implode("\n        ", $selectLines);
        $groupBlock = implode("\n        ", $groupLines);

        return <<<PHP
    public function apply(string \$sql): string
    {
        \$select = [];
        {$selectBlock}
        if (\$select === []) {
            throw new \\RuntimeException('Projection requires at least one field or aggregate');
        }

        \$group = [];
        {$groupBlock}

        \$hasFields = \$this->fields !== [];
        \$hasAggregates = \$this->aggregates !== [];
        if (\$hasFields && \$hasAggregates && \$group === []) {
            throw new \\RuntimeException('Projection with aggregates requires groupBy');
        }

        if (strpos(\$sql, '/*projection*/') === false) {
            throw new \\RuntimeException('Projection placeholder not found in SQL');
        }
        \$sql = str_replace('/*projection*/', implode(', ', \$select), \$sql);

        if (strpos(\$sql, '/*groupBy*/') !== false) {
            \$groupSql = \$group !== [] ? ' GROUP BY ' . implode(', ', \$group) : '';
            \$sql = str_replace('/*groupBy*/', \$groupSql, \$sql);
        } elseif (\$group !== []) {
            throw new \\RuntimeException('Projection groupBy placeholder not found in SQL');
        }

        return \$sql;
    }
PHP;
    }
}

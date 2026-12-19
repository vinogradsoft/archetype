<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ProjectionIr;

final class ProjectionGenerator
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

        $columns = $groupable = [];
        $body = new CodeWriter();
        foreach ($projection->getFields() as $field) {
            $name = $field->getName();
            $groupable[$name] = $field->getColumn();
            $columns[$name] = $field->getColumn() . ' AS "' . $name . '"';
            $body->addBlock($this->renderChoice('select', 'selected', $name), 1);
            $body->addBlock($this->renderChoice('groupBy', 'groups', $name), 1);
        }
        foreach ($projection->getAggregates() as $aggregate) {
            $name = $aggregate->getName();
            $columns[$name] = strtoupper($aggregate->getFunction()) . '(' . $aggregate->getColumn() . ') AS "' . $name . '"';
            $body->addBlock($this->renderChoice('select', 'selected', $name), 1);
        }
        $columnList = $this->context->renderArrayLiteral($columns, 4);
        $groupList = $this->context->renderArrayLiteral($groupable, 4);
        $methods = $body->toString();

        $body = <<<PHP
    private const array COLUMNS = {$columnList};
    private const array GROUPABLE = {$groupList};

    /** @var array<string, true> */
    private array \$selected = [];
    /** @var array<string, true> */
    private array \$groups = [];
{$methods}

    public function apply(string \$sql, string \$dialect = 'portable'): string
    {
        if (\$this->selected === []) {
            throw new \\RuntimeException('Projection requires at least one field or aggregate');
        }

        \$select = array_intersect_key(self::COLUMNS, \$this->selected);
        \$fields = array_intersect_key(self::GROUPABLE, \$this->selected);
        \$group = array_intersect_key(self::GROUPABLE, \$this->groups);
        if (\$fields !== [] && count(\$fields) < count(\$select) && \$group === []) {
            throw new \\RuntimeException('Projection with aggregates requires groupBy');
        }
        if (\$group !== []) {
            \$missing = array_diff(\$fields, \$group);
            if (\$missing !== []) {
                throw new \\RuntimeException('Projection field must be grouped: ' . array_key_first(\$missing));
            }
        }
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::applyProjection(\$sql, array_values(\$select), array_values(\$group), \$dialect);
    }
PHP;
        return $this->classes->render($namespace, $class, $body);
    }

    private function renderChoice(string $prefix, string $property, string $name): string
    {
        $method = $prefix . $this->context->studly($name);
        $key = var_export($name, true);

        return <<<PHP
    public function {$method}(): self
    {
        \$this->{$property}[{$key}] = true;
        return \$this;
    }
PHP;
    }
}

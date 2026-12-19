<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;

final class PaginationGenerator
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
        foreach ($mapper->getPaginationList() as $pagination) {
            $class = $mapper->getNamespace() . '\\' . $pagination->getId();
            $files[$this->context->psr0Path($class)] = $this->renderPagination($pagination, $class);
        }
        return $files;
    }

    private function renderPagination(PaginationIr $pagination, string $classFqcn): string
    {
        $namespace = $this->context->namespaceOf($classFqcn);
        $class = $this->context->classNameOf($classFqcn);

        $bodyWriter = new CodeWriter();
        $bodyWriter->addBlock($this->renderPageMethod($pagination), 0);
        $bodyWriter->addBlock($this->renderLimitMethod(), 2);
        if ($pagination->getMode() === PaginationIr::MODE_OFFSET) {
            $bodyWriter->addBlock($this->renderOffsetMethod(), 2);
        } else {
            $bodyWriter->addBlock($this->renderOffsetNotSupportedMethod(), 2);
            $bodyWriter->addBlock($this->renderAfterMethod($pagination), 2);
            foreach ($pagination->getFields() as $field) {
                $bodyWriter->addBlock($this->renderAfterFieldMethod($field->getName()), 2);
            }
        }
        $bodyWriter->addBlock($this->renderApplyMethod($pagination), 2);
        $body = $bodyWriter->toString();

        $props = $pagination->getMode() === PaginationIr::MODE_KEYSET
            ? "    /** @var array<string, mixed> */\n    private array \$cursor = [];\n"
            : "    private ?int \$offset = null;\n";

        $body = <<<PHP
    private ?int \$limit = null;
{$props}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body);
    }

    private function renderPageMethod(PaginationIr $pagination): string
    {
        if ($pagination->getMode() === PaginationIr::MODE_KEYSET) {
            return <<<PHP
    public function page(int \$page, int \$size): self
    {
        throw new \\RuntimeException('Keyset pagination does not support page');
    }
PHP;
        }

        return <<<PHP
    public function page(int \$page, int \$size): self
    {
        \$page = max(1, \$page);
        \$size = max(0, \$size);
        \$offset = (\$page - 1) * \$size;
        if (!is_int(\$offset)) {
            throw new \\OutOfRangeException('Page offset exceeds the integer range');
        }
        \$this->limit = \$size;
        \$this->offset = \$offset;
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

    private function renderApplyMethod(PaginationIr $pagination): string
    {
        if ($pagination->getMode() === PaginationIr::MODE_OFFSET) {
            return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null, string \$dialect = 'portable'): array
    {
        \$bind = \$bind ?? [];
        if (\$this->limit !== null) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause(\$sql, \$this->limit, \$dialect);
        }
        if (\$this->offset !== null) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause(\$sql, \$this->offset, \$dialect);
        }
        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
        }

        $fields = $pagination->getFields();
        $fieldNames = array_map(static fn($field): string => $field->getName(), $fields);
        $fieldNamesExport = $this->context->renderArrayLiteral($fieldNames, 8);

        $counter = 0;
        $clauses = [];
        $fieldCount = count($fields);
        for ($i = 0; $i < $fieldCount; $i++) {
            $parts = [];
            for ($j = 0; $j <= $i; $j++) {
                $field = $fields[$j];
                $nameKey = var_export($field->getName(), true);
                $operator = $j < $i ? '=' : ($field->getDir() === 'ASC' ? '>' : '<');
                $comparison = var_export($field->getColumn() . ' ' . $operator . ' :', true);
                $param = '__page' . $counter++;
                $parts[] = "\$param = \\Archetype\\Codegen\\Runtime\\SqlHelper::availableParamName('{$param}', \$bind);";
                $parts[] = "\$bind[\$param] = \$this->cursor[{$nameKey}];";
                $parts[] = "\$andParts[] = {$comparison} . \$param;";
            }
            $block = implode("\n            ", $parts);
            $clauses[] = <<<PHP
            \$andParts = [];
            {$block}
            \$orParts[] = '(' . implode(' AND ', \$andParts) . ')';
PHP;
        }
        $clausesBlock = implode("\n", $clauses);

        $orders = array_map(static fn($field): string => $field->getColumn() . ' ' . $field->getDir(), $fields);
        $orderBlock = $this->context->renderArrayLiteral($orders, 8);

        return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null, string \$dialect = 'portable'): array
    {
        \$bind = \$bind ?? [];
        \\Archetype\\Codegen\\Runtime\\SqlHelper::assertKeysetSource(\$sql, \$dialect);
        if (\$this->cursor !== []) {
            \$required = {$fieldNamesExport};
            foreach (\$required as \$name) {
                if (!array_key_exists(\$name, \$this->cursor)) {
                    throw new \\RuntimeException('Missing cursor value for keyset field: ' . \$name);
                }
            }
            \$orParts = [];
{$clausesBlock}
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, implode(' OR ', \$orParts), \$dialect);
        }

        \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses(\$sql, {$orderBlock}, \$dialect);
        if (\$this->limit !== null) {
            \$sql = \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause(\$sql, \$this->limit, \$dialect);
        }

        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
    }

    private function renderAfterMethod(PaginationIr $pagination): string
    {
        $allowed = array_map(static fn($field): string => $field->getName(), $pagination->getFields());
        $allowedExpr = $this->context->renderArrayLiteral($allowed, 8);

        return <<<PHP
    /**
     * @param array<string, mixed> \$cursor
     */
    public function after(array \$cursor): self
    {
        \$allowed = {$allowedExpr};
        foreach (\$cursor as \$key => \$value) {
            if (!in_array(\$key, \$allowed, true)) {
                throw new \\RuntimeException('Unknown keyset field: ' . \$key);
            }
            if (\$value === null) {
                throw new \\RuntimeException('Null cursor value for keyset field: ' . \$key);
            }
        }
        \$this->cursor = \$cursor;
        return \$this;
    }
PHP;
    }

    private function renderAfterFieldMethod(string $name): string
    {
        $suffix = $this->context->studly($name);
        $methodName = "after{$suffix}";
        $key = var_export($name, true);

        return <<<PHP
    public function {$methodName}(mixed \$value): self
    {
        if (\$value === null) {
            throw new \\RuntimeException('Null cursor value for keyset field: ' . {$key});
        }
        \$this->cursor[{$key}] = \$value;
        return \$this;
    }
PHP;
    }

    private function renderOffsetNotSupportedMethod(): string
    {
        return <<<PHP
    public function offset(int \$offset): self
    {
        throw new \\RuntimeException('Keyset pagination does not support offset');
    }
PHP;
    }
}

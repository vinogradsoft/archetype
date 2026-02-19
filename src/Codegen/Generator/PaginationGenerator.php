<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;

final class PaginationGenerator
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
        $bodyWriter->addBlock($this->renderAppendWhereMethod(), 2);
        $bodyWriter->addBlock($this->renderAppendOrderMethod(), 2);
        $bodyWriter->addBlock($this->renderAppendLimitMethod(), 2);
        $bodyWriter->addBlock($this->renderAppendOffsetMethod(), 2);
        $bodyWriter->addBlock($this->renderNextParamNameMethod(), 2);
        $body = $bodyWriter->toString();

        $props = $pagination->getMode() === PaginationIr::MODE_KEYSET
            ? "    /** @var array<string, mixed> */\n    private array \$cursor = [];\n"
            : '';

        return <<<PHP
<?php
declare(strict_types=1);

namespace {$namespace};

final class {$class}
{
    private ?int \$limit = null;
    private ?int \$offset = null;
{$props}

{$body}
}
PHP;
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
        \$this->limit = \$size;
        \$this->offset = (\$page - 1) * \$size;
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
    public function apply(string \$sql, ?array \$bind = null): array
    {
        \$bind = \$bind ?? [];
        if (\$this->limit !== null) {
            \$sql = \$this->appendLimit(\$sql, \$this->limit);
        }
        if (\$this->offset !== null) {
            \$sql = \$this->appendOffset(\$sql, \$this->offset);
        }
        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
        }

        $fields = $pagination->getFields();
        $fieldNames = array_map(static fn($field): string => $field->getName(), $fields);
        $fieldNamesExport = $this->context->renderArrayLiteral($fieldNames, 8);

        $clauses = [];
        $fieldCount = count($fields);
        for ($i = 0; $i < $fieldCount; $i++) {
            $parts = [];
            for ($j = 0; $j < $i; $j++) {
                $field = $fields[$j];
                $nameKey = var_export($field->getName(), true);
                $columnExpr = var_export($field->getColumn(), true);
                $parts[] = "\$param = \$this->nextParamName(\$bind, \$counter++);";
                $parts[] = "\$bind[\$param] = \$this->cursor[{$nameKey}];";
                $parts[] = "\$andParts[] = {$columnExpr} . ' = :' . \$param;";
            }
            $field = $fields[$i];
            $nameKey = var_export($field->getName(), true);
            $columnExpr = var_export($field->getColumn(), true);
            $op = $field->getDir() === 'ASC' ? '>' : '<';
            $opExpr = var_export($op, true);
            $parts[] = "\$param = \$this->nextParamName(\$bind, \$counter++);";
            $parts[] = "\$bind[\$param] = \$this->cursor[{$nameKey}];";
            $parts[] = "\$andParts[] = {$columnExpr} . ' ' . {$opExpr} . ' :' . \$param;";
            $block = implode("\n            ", $parts);
            $clauses[] = <<<PHP
            \$andParts = [];
            {$block}
            \$orParts[] = '(' . implode(' AND ', \$andParts) . ')';
PHP;
        }
        $clausesBlock = implode("\n", $clauses);

        $orderParts = [];
        foreach ($fields as $field) {
            $columnExpr = var_export($field->getColumn(), true);
            $dirExpr = var_export($field->getDir(), true);
            $orderParts[] = "{$columnExpr} . ' ' . {$dirExpr}";
        }
        $orderBlock = implode("\n        ", array_map(static fn($line): string => "\$order[] = {$line};", $orderParts));

        return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null): array
    {
        \$bind = \$bind ?? [];
        if (\$this->cursor !== []) {
            \$required = {$fieldNamesExport};
            foreach (\$required as \$name) {
                if (!array_key_exists(\$name, \$this->cursor)) {
                    throw new \\RuntimeException('Missing cursor value for keyset field: ' . \$name);
                }
            }
            \$counter = 0;
            \$orParts = [];
{$clausesBlock}
            if (\$orParts !== []) {
                \$sql = \$this->appendWhere(\$sql, implode(' OR ', \$orParts));
            }
        }

        \$order = [];
        {$orderBlock}
        if (\$order !== []) {
            \$sql = \$this->appendOrder(\$sql, \$order);
        }

        if (\$this->limit !== null) {
            \$sql = \$this->appendLimit(\$sql, \$this->limit);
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
            \$this->cursor[\$key] = \$value;
        }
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

    private function renderAppendWhereMethod(): string
    {
        return <<<PHP
    private function appendWhere(string \$sql, string \$clause): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(\$sql, \$clause);
    }
PHP;
    }

    private function renderAppendOrderMethod(): string
    {
        return <<<PHP
    /**
     * @param string[] \$orders
     */
    private function appendOrder(string \$sql, array \$orders): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses(\$sql, \$orders);
    }
PHP;
    }

    private function renderNextParamNameMethod(): string
    {
        return <<<PHP
    private function nextParamName(array \$bind, int \$index): string
    {
        \$base = '__page' . \$index;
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

    private function renderAppendLimitMethod(): string
    {
        return <<<PHP
    private function appendLimit(string \$sql, int \$limit): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause(\$sql, \$limit);
    }
PHP;
    }

    private function renderAppendOffsetMethod(): string
    {
        return <<<PHP
    private function appendOffset(string \$sql, int \$offset): string
    {
        return \\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause(\$sql, \$offset);
    }
PHP;
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationFieldIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Php\GeneratedNames;

final class PaginationGenerator
{
    public const string LIMIT_METHOD = <<<'PHP'
    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);
        return $this;
    }
PHP;

    public const string OFFSET_METHOD = <<<'PHP'
    public function offset(int $offset): self
    {
        $this->offset = max(0, $offset);
        return $this;
    }
PHP;

    public const string APPLY_BOUNDS = <<<'PHP'

        if ($this->limit !== null || $this->offset !== null) {
            $sql = \Archetype\Sql\SqlClauses::appendPageBounds($sql, $this->limit, $this->offset, $dialect);
        }
PHP;

    public function __construct(
        private readonly PhpClassWriter $classes,
    ) {}

    /**
     * @return array<string, string> path => contents
     */
    public function render(MapperIr $mapper): array
    {
        $files = [];
        foreach ($mapper->getPaginationList() as $pagination) {
            $class = GeneratedNames::queryClass($mapper->getNamespace(), $pagination->getId());
            $files[GeneratedNames::psr0Path($class)] = $this->renderPagination($pagination, $class);
        }
        return $files;
    }

    private function renderPagination(PaginationIr $pagination, string $classFqcn): string
    {
        $namespace = GeneratedNames::namespaceOf($classFqcn);
        $class = GeneratedNames::shortClass($classFqcn);

        $bodyWriter = new CodeWriter();
        $bodyWriter->addBlock($this->renderPageMethod($pagination), 0);
        $bodyWriter->addBlock(self::LIMIT_METHOD, 2);
        $props = "    private ?int \$limit = null;\n";
        if ($pagination->getMode() === PaginationIr::MODE_OFFSET) {
            $props .= "    private ?int \$offset = null;\n";
            $bodyWriter->addBlock(self::OFFSET_METHOD, 2);
        } else {
            $bodyWriter->addBlock($this->renderOffsetNotSupportedMethod(), 2);
            $bodyWriter->addBlock($this->renderAfterMethod(), 2);
            $names = [];
            foreach ($pagination->getFields() as $field) {
                $names[$field->getName()] = true;
                $bodyWriter->addBlock($this->renderAfterFieldMethod($field->getName()), 2);
            }
            $allowed = PhpLiteral::renderArrayLiteral($names, 4);
            $props = "    private const array FIELDS = {$allowed};\n\n" . $props . <<<'PHP'
    /** @var array<string, mixed> */
    private array $cursor = [];

PHP;
        }
        $bodyWriter->addBlock($this->renderApplyMethod($pagination), 2);
        $body = $bodyWriter->toString();

        $body = <<<PHP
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

    private function renderApplyMethod(PaginationIr $pagination): string
    {
        if ($pagination->getMode() === PaginationIr::MODE_OFFSET) {
            $bounds = self::APPLY_BOUNDS;
            return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null, string \$dialect = 'portable'): array
    {
        \$bind = \$bind ?? [];{$bounds}
        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
        }

        $predicate = $this->renderCursorPredicate($pagination);
        $orders = array_map(static fn($field): string => $field->getColumn() . ' ' . $field->getDir(), $pagination->getFields());
        $order = var_export(implode(', ', $orders), true);

        return <<<PHP
    /**
     * @param array<string, mixed>|null \$bind
     * @return array{sql:string, bind:array}
     */
    public function apply(string \$sql, ?array \$bind = null, string \$dialect = 'portable'): array
    {
        \$bind = \$bind ?? [];
        \$predicate = null;
        if (\$this->cursor !== []) {
            foreach (self::FIELDS as \$name => \$_) {
                if (!array_key_exists(\$name, \$this->cursor)) {
                    throw new \\RuntimeException('Missing cursor value for keyset field: ' . \$name);
                }
            }
{$predicate}
        }
        \$sql = \\Archetype\\Sql\\SqlClauses::applyKeyset(\$sql, \$predicate, {$order}, \$this->limit, \$dialect);
        return ['sql' => \$sql, 'bind' => \$bind];
    }
PHP;
    }

    private function renderCursorPredicate(PaginationIr $pagination): string
    {
        $code = new CodeWriter(baseIndent: 12);
        $sql = '';
        $position = 0;
        foreach ($this->cursorTokens($pagination->getFields()) as $token) {
            if (is_string($token)) {
                $sql .= $token;
                continue;
            }
            $key = var_export($token->getName(), true);
            $literal = var_export($sql, true);
            $sql = '';
            $assign = $position === 0 ? '=' : '.=';
            $param = '__page' . $position++;
            $code->line("\$param = \\Archetype\\Sql\\SqlParameters::availableParamName('{$param}', \$bind);");
            $code->line("\$bind[\$param] = \$this->cursor[{$key}];");
            $code->line("\$predicate {$assign} {$literal} . \$param;");
        }
        $code->line("\$predicate .= " . var_export($sql, true) . ';');
        return $code->toString();
    }

    /**
     * A key follows the cursor if its first half follows, or ties and the second half follows.
     * Splitting in half keeps SQL nesting logarithmic. Every occurrence needs its own PDO name.
     * @param list<PaginationFieldIr> $fields
     * @return \Generator<int, string|PaginationFieldIr> SQL literals interleaved with cursor bindings.
     */
    private function cursorTokens(array $fields, bool $groupSingle = true): \Generator
    {
        $middle = intdiv(count($fields), 2);
        if ($middle === 0) {
            $field = $fields[0] ?? throw new \LogicException('Keyset requires at least one field');
            yield ($groupSingle ? '(' : '') . $field->getColumn()
                . ($field->getDir() === PaginationFieldIr::DIR_ASC ? ' > :' : ' < :');
            yield $field;
            if ($groupSingle) {
                yield ')';
            }
            return;
        }

        $left = array_slice($fields, 0, $middle);
        yield '(';
        yield from $this->cursorTokens($left);
        yield ' OR (';
        foreach ($left as $field) {
            yield $field->getColumn() . ' = :';
            yield $field;
            yield ' AND ';
        }
        yield from $this->cursorTokens(array_slice($fields, $middle), groupSingle: false);
        yield '))';
    }

    private function renderAfterMethod(): string
    {
        return <<<PHP
    /**
     * @param array<string, mixed> \$cursor
     */
    public function after(array \$cursor): self
    {
        foreach (\$cursor as \$key => \$value) {
            if (!isset(self::FIELDS[\$key])) {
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
        $methodName = GeneratedNames::cursor($name);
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

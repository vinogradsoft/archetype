<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\SqlAlternatives;
use Archetype\Codegen\Analysis\SqlVisitor;
use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;

/**
 * @internal Keep only the possible first and last fragments. An empty string
 * means control can pass through the entire block without emitting any SQL.
 * @phpstan-type Edges array{list<string>, list<string>}
 * @extends SqlVisitor<Edges>
 */
final class SqlParameterBoundaries extends SqlVisitor
{
    private const array EMPTY = [[''], ['']];

    private function __construct(
        private readonly SqlDialect $dialect,
        private readonly bool $auto,
        private readonly SqlSetNode|SqlWhereNode|SqlTrimNode|SqlForeachNode|null $container = null,
        private readonly ?self $parent = null,
    ) {}

    /** @param SqlNode[] $nodes */
    public static function validate(array $nodes, string $template, ?SqlDialect $target): void
    {
        if (count($nodes) === 1 && $nodes[0] instanceof SqlTextNode) {
            return;
        }
        // The template omits loop separators, which can themselves supply a prefix.
        // Where the spans agree, SQLite covers the other dialects' prefixes.
        (new self($target ?? SqlDialect::Sqlite, $target === null))->sequence($nodes);
        if ($target === null && SqlLexicalRules::variesOnMySql($template)) {
            (new self(SqlDialect::MySql, true))->sequence($nodes);
        }
        if ($target === null && (SqlLexicalRules::variesOnSqlite($template) || SqlLexicalRules::hasBackslashQuotes($template))) {
            (new self(SqlDialect::PgSql, true))->sequence($nodes);
        }
    }

    /**
     * @param SqlNode[] $nodes
     * @return Edges
     */
    private function sequence(array $nodes): array
    {
        $edges = self::EMPTY;
        foreach ($nodes as $node) {
            $edges = $this->join($edges, $this->visit($node));
        }
        return $edges;
    }

    /**
     * @param Edges $left
     * @param Edges $right
     * @return Edges
     */
    private function join(array $left, array $right): array
    {
        if ($left === self::EMPTY) {
            return $right;
        }
        if ($right === self::EMPTY) {
            return $left;
        }
        foreach ($left[1] as $end) {
            $sqlitePrefix = $end !== '' && $this->dialect === SqlDialect::Sqlite && SqlLexer::sqlitePrefix($end, strlen($end) - 1);
            if (!$sqlitePrefix && !str_contains($end, ':')) {
                continue;
            }
            foreach ($right[0] as $start) {
                if (!$sqlitePrefix && str_starts_with($start, '${')) {
                    // Only the formatted value determines the actual first byte.
                    continue;
                }
                $name = SqlLexer::parameterAtJoin($end, $start, $this->dialect->lexerMode());
                if ($name !== null) {
                    if ($sqlitePrefix || ($end[-1] === ':' && $start[0] !== ':')) {
                        throw SqlTextProcessor::driverParameterError($end[-1] . $name, $this->auto);
                    }
                    if ($this->dialect === SqlDialect::Sqlite && $end[-1] !== ':' && SqlLexer::sqliteParameterSuffix($start, 0)) {
                        throw SqlTextProcessor::sqliteSuffixError("#{{$name}}", $this->auto);
                    }
                    throw new MappingException("Separate SQL placeholder '#{{$name}}' from adjacent text at a dynamic tag boundary");
                }
            }
        }
        return [$this->outer($left[0], $right[0], true), $this->outer($right[1], $left[1], false)];
    }

    /**
     * @param list<string> $outside
     * @param list<string> $inside
     * @return list<string>
     */
    private function outer(array $outside, array $inside, bool $first): array
    {
        if ($outside === ['']) {
            return $inside;
        }
        if ($this->container === null && count($outside) === 1 && !in_array($outside[0], ['.', ':', '$'], true)) {
            return $outside;
        }
        $edges = [];
        foreach ($outside as $edge) {
            if ($edge === '') {
                array_push($edges, ...$inside);
                continue;
            }
            // Keep the next fragment behind a removable delimiter. Within the
            // block the delimiter still separates tokens until the wrapper runs.
            if ($this->continuation($edge, $first) === null) {
                $edges[] = $edge;
                continue;
            }
            foreach ($inside as $next) {
                $edges[] = $first ? $edge . $next : $next . $edge;
            }
        }
        if (count($edges) <= 1) {
            return $edges;
        }
        // Keep one witness per observable boundary, before and after trimming.
        // A chain of optional comments must not build every subset of comments.
        $examples = [];
        foreach ($edges as $edge) {
            $key = $this->key($edge, $first);
            if (!isset($examples[$key]) || strlen($edge) < strlen($examples[$key])) {
                $examples[$key] = $edge;
            }
        }
        return array_values($examples);
    }

    /** What can expose another piece of the same edge, even through a nested clause? */
    private function continuation(string $edge, bool $first): ?string
    {
        if ($edge === '.' || $edge === '' || (!$first && ($edge === ':' || $edge === '$'))) {
            return $edge;
        }
        if ($this->container === null) {
            return null;
        }
        $sql = SqlFragments::normalizeSql($edge, $this->dialect->lexerMode());
        if ($sql === '') {
            // Whitespace disappears next to code. A comment remains a separator.
            return trim($edge) === '' ? 'space' : 'comment';
        }
        if ($sql === '.' || (!$first && ($sql === ':' || $sql === '$'))) {
            return $sql;
        }
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            $node = $scope->container;
            if ($node instanceof SqlTrimNode) {
                // An override such as "AND X" can straddle two adjacent nodes.
                $tokens = $first ? $node->getPrefixOverrides() : $node->getSuffixOverrides();
                foreach ($tokens as $token) {
                    if ($first ? str_starts_with(strtolower($token), strtolower($sql))
                        : str_ends_with(strtolower($token), strtolower($sql))) {
                        return 'trim ' . $sql;
                    }
                }
            }
            if ($node !== null && !$node instanceof SqlForeachNode && $scope->wrapped($sql) === '') {
                return 'clause';
            }
        }
        return null;
    }

    private function key(string $edge, bool $first): string
    {
        if ($edge === '' || $this->container === null) {
            return self::boundary($edge, $first);
        }
        $more = $this->continuation($edge, $first);
        if ($more !== null) {
            return $more . "\0" . $edge[0] . $edge[-1];
        }
        return self::boundary($edge, $first) . "\0" . $this->parent?->key($this->wrapped($edge), $first);
    }

    private static function boundary(string $sql, bool $first): string
    {
        if ($sql === '' || $sql === '.') {
            return $sql;
        }
        // A right neighbour can extend an identifier, a path, or a colon.
        if ($first) {
            return substr($sql, 0, 2);
        }
        return match (true) {
            SqlLexer::sqlitePrefix($sql, strlen($sql) - 1) => $sql[-1],
            str_ends_with($sql, '::') => '::',
            str_ends_with($sql, ':') => ':',
            str_ends_with($sql, '.') && SqlLexer::trailingParameter(substr($sql, 0, -1)) !== null => ':path.',
            SqlLexer::trailingParameter($sql) !== null => ':name',
            default => 'other',
        };
    }

    private function wrapped(string $sql): string
    {
        $mode = $this->dialect->lexerMode();
        $sql = SqlFragments::normalizeSql($sql, $mode);
        return $this->container === null || $this->container instanceof SqlForeachNode
            ? $sql : SqlAlternatives::wrap($this->container, $sql, $mode);
    }

    /**
     * @param Edges $a
     * @param Edges $b
     * @return Edges
     */
    private static function either(array $a, array $b): array
    {
        return [array_values(array_unique([...$a[0], ...$b[0]])), array_values(array_unique([...$a[1], ...$b[1]]))];
    }

    /** @return Edges */
    private static function literal(string $sql): array
    {
        return [[$sql], [$sql]];
    }

    protected function text(SqlTextNode $node): array
    {
        return self::literal(SqlGrammar::specializeSql($node->getSql(), $this->dialect));
    }

    protected function bind(SqlBindNode $node): array
    {
        return self::EMPTY;
    }

    protected function condition(SqlIfNode $node): array
    {
        return self::either(self::EMPTY, $this->sequence($node->getChildren()));
    }

    protected function choice(SqlChooseNode $node): array
    {
        $edges = $this->sequence($node->getOtherwise() ?? []);
        foreach ($node->getWhens() as $when) {
            $edges = self::either($edges, $this->sequence($when->getChildren()));
        }
        return $edges;
    }

    protected function loop(SqlForeachNode $node): array
    {
        $loop = new self($this->dialect, $this->auto, $node, $this);
        [$first, $last] = $loop->sequence($node->getChildren());
        $item = [
            array_values(array_diff(array_map($loop->wrapped(...), $first), [''])),
            array_values(array_diff(array_map($loop->wrapped(...), $last), [''])),
        ];
        // Any two surviving iterations can be neighbours. An item consisting
        // of just "." or ":" can expose the separator to an outer fragment.
        $pair = $this->join($this->join($item, self::literal($node->getSeparator() ?? '')), $item);
        if ($pair !== $item) {
            $item = self::either($item, $pair);
        }
        $open = self::literal($node->getOpen() ?? '');
        $close = self::literal($node->getClose() ?? '');
        $empty = $node->getEmptySql();
        $body = $node->getEmptyMode() === 'null' ? self::either($item, self::literal('NULL')) : $item;
        $result = $body === [[], []] ? $body : $this->join($this->join($open, $body), $close);
        return match (true) {
            $empty !== null => self::either($result, $this->text($empty)),
            $node->getEmptyMode() === 'skip' => self::either($result, self::EMPTY),
            default => $result,
        };
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): array
    {
        $clause = new self($this->dialect, $this->auto, $node, $this);
        [$first, $last] = $clause->sequence($node->getChildren());
        return [array_map($clause->wrapped(...), $first), array_map($clause->wrapped(...), $last)];
    }
}

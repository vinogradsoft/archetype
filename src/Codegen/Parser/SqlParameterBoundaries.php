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
        (new self($target ?? SqlDialect::Sqlite, $target === null))->statement($nodes);
        if ($target === null && SqlLexicalRules::variesOnMySql($template)) {
            (new self(SqlDialect::MySql, true))->statement($nodes);
        }
        if ($target === null && (SqlLexicalRules::variesOnSqlite($template) || SqlLexicalRules::hasBackslashQuotes($template))) {
            (new self(SqlDialect::PgSql, true))->statement($nodes);
        }
    }

    /** @param SqlNode[] $nodes */
    private function statement(array $nodes): void
    {
        [$first] = $this->sequence($nodes);
        $this->checkLeadingNumbers($first);
    }

    /** @param list<string> $starts */
    private function checkLeadingNumbers(array $starts, string $end = ''): void
    {
        foreach ($starts as $start) {
            $at = strpos($start, '$');
            if ($at === false || ($at !== 0 && $this->container === null)) {
                continue;
            }
            $number = SqlLexer::dollarNumberAt($start, $at, $this->dialect->lexerMode());
            if ($number === null) {
                continue;
            }
            // A comma removed by an enclosing trim is still a separator when
            // a previous child supplies code ahead of that comma.
            $prefix = substr($start, 0, $at + 1);
            if (!$this->leadingDollar($prefix)) {
                continue;
            }
            if ($end !== '' && (($at === 0 && (SqlLexer::continuesIdentifier($end[-1]) || self::endsInSubstitution($end)))
                || $this->leadingDollar($end . $prefix))) {
                continue;
            }
            throw SqlTextProcessor::driverParameterError($number, $this->auto);
        }
    }

    /** Only the enclosing sequence knows the preceding byte of a leading dollar. */
    private function leadingDollar(string $edge): bool
    {
        for ($scope = $this; $edge !== '$' && $scope?->container !== null; $scope = $scope->parent) {
            $edge = $scope->wrapped($edge);
        }
        return $edge === '$';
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
        $mode = $this->dialect->lexerMode();
        foreach ($left[1] as $end) {
            if ($end === '') {
                continue;
            }
            $this->checkLeadingNumbers($right[0], $end);
            $prefix = SqlLexer::parameterPrefix($end, strlen($end) - 1, $mode);
            if (!$prefix && !str_contains($end, ':')) {
                continue;
            }
            foreach ($right[0] as $start) {
                if (!$prefix && str_starts_with($start, '${')) {
                    // Only the formatted value determines the actual first byte.
                    continue;
                }
                $name = SqlLexer::parameterAtJoin($end, $start, $mode);
                if ($name !== null) {
                    if ($end[-1] === '$' && ctype_digit($start[0])
                        && ($this->leadingDollar($end) || self::endsInSubstitution(substr($end, 0, -1)))) {
                        continue;
                    }
                    if ($prefix || ($end[-1] === ':' && ($start[0] !== ':' || $name[0] === ':'))) {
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

    private static function endsInSubstitution(string $sql): bool
    {
        // In ${column}$<if>1</if> only the formatted column determines whether
        // the dollar belongs to a word. The generated join sees the real byte.
        return str_ends_with($sql, '}') && preg_match('/\$\{' . SqlLexer::PLACEHOLDER_NAME . '\}\z/', $sql) === 1;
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
        if ($this->container === null && count($outside) === 1 && $this->continuation($outside[0], $first) === null) {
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
        $sql = $this->container === null ? $edge : SqlFragments::normalizeSql($edge, $this->dialect->lexerMode());
        if ($sql === '') {
            // Whitespace disappears next to code. A comment remains a separator.
            return trim($edge) === '' ? 'space' : 'comment';
        }
        if ($sql === '.' || $sql === '$' || (!$first && $sql === ':')) {
            return $sql;
        }
        // A group of just colons can acquire more pairs or a name from either side.
        if ($this->dialect === SqlDialect::Sqlite && $sql[0] === ':' && strspn($sql, ':') === strlen($sql)) {
            return self::colonKey(strlen($sql));
        }
        if ($this->container === null) {
            return null;
        }
        if ($first && str_ends_with($edge, '$') && $this->leadingDollar($edge)) {
            return 'trim ' . $sql;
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
            return $this->boundary($edge, $first);
        }
        $more = $this->continuation($edge, $first);
        if ($more !== null) {
            return $more . "\0" . $edge[0] . $edge[-1];
        }
        return $this->boundary($edge, $first) . "\0" . $this->parent?->key($this->wrapped($edge), $first);
    }

    // Keep a single colon distinct from even and odd namespace prefixes, irrespective of length.
    private static function colonKey(int $count): string
    {
        return $count === 1 ? ':' : ($count % 2 === 0 ? '::' : ':::');
    }

    private function boundary(string $sql, bool $first): string
    {
        if ($sql === '' || $sql === '.') {
            return $sql;
        }
        if ($this->dialect === SqlDialect::Sqlite && ($first ? $sql[0] : $sql[-1]) === ':') {
            $count = $first ? strspn($sql, ':') : SqlLexer::trailingColons($sql);
            $key = self::colonKey($count);
            if ($count === strlen($sql)) {
                return 'only' . $key;
            }
            return $first ? $key . substr($sql, $count, 2) : 'end' . $key;
        }
        // A right neighbour can extend an identifier, a path, or a colon.
        if ($first) {
            return substr($sql, 0, 2);
        }
        return match (true) {
            str_ends_with($sql, '}$') && self::endsInSubstitution(substr($sql, 0, -1)) => 'substitution$',
            SqlLexer::parameterPrefix($sql, strlen($sql) - 1, $this->dialect->lexerMode()) => $sql[-1],
            str_ends_with($sql, '::') => '::',
            str_ends_with($sql, ':') => ':',
            str_ends_with($sql, '.') && SqlLexer::trailingParameter(substr($sql, 0, -1)) !== null => ':path.',
            SqlLexer::trailingParameter($sql) !== null => ':name',
            // A following fragment may consist solely of a dollar sign.
            self::endsInSubstitution($sql) => 'substitution',
            SqlLexer::continuesIdentifier($sql[-1]) => 'word',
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
        if (!$node instanceof SqlTrimNode || $node->getPrefix() !== null) {
            $this->checkLeadingNumbers(array_map(ltrim(...), $first));
        }
        return [array_map($clause->wrapped(...), $first), array_map($clause->wrapped(...), $last)];
    }
}

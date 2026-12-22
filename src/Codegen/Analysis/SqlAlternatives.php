<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Sql\SqlFragments;

/**
 * @internal Compile-time analysis only. Never execute these fragments.
 * @extends SqlVisitor<list<string>|null>
 */
final class SqlAlternatives extends SqlVisitor
{
    // Bound work on independent conditions. Unknown is safer than dropping an alternative.
    private const int LIMIT = 32;

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    private function __construct(private readonly string $mode) {}

    /**
     * @param 'portable'|'standard'|'mysql'|'sqlite' $mode
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    public static function expand(array $nodes, string $mode = 'portable'): ?array
    {
        return (new self($mode))->combinations($nodes);
    }

    /**
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    private function combinations(array $nodes): ?array
    {
        $prefixes = [''];
        foreach ($nodes as $node) {
            $suffixes = $this->visit($node);
            if ($suffixes === null || count($prefixes) * count($suffixes) > self::LIMIT) {
                return null;
            }
            $next = [];
            foreach ($prefixes as $prefix) {
                foreach ($suffixes as $suffix) {
                    $next[] = $prefix . $suffix;
                }
            }
            $prefixes = array_values(array_unique($next));
        }
        return $prefixes;
    }

    protected function text(SqlTextNode $node): ?array
    {
        return $node->getTextParams() === [] ? [$node->getSql()] : null;
    }

    protected function bind(SqlBindNode $node): array
    {
        return [''];
    }

    protected function condition(SqlIfNode $node): ?array
    {
        $body = $this->combinations($node->getChildren());
        return $body === null ? null : ['', ...$body];
    }

    protected function choice(SqlChooseNode $node): ?array
    {
        $choices = $this->combinations($node->getOtherwise() ?? []);
        foreach ($node->getWhens() as $when) {
            $body = $this->combinations($when->getChildren());
            if ($choices === null || $body === null || count($choices) + count($body) > self::LIMIT) {
                return null;
            }
            array_push($choices, ...$body);
        }
        return $choices;
    }

    protected function loop(SqlForeachNode $node): null
    {
        // Zero or more iterations cannot prove an old key.
        return null;
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): ?array
    {
        $body = $this->combinations($node->getChildren());
        return $body === null ? null : array_map(fn(string $text): string => self::wrap($node, $text, $this->mode), $body);
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public static function wrap(SqlSetNode|SqlWhereNode|SqlTrimNode $node, string $text, string $mode = 'portable'): string
    {
        return match (true) {
            $node instanceof SqlSetNode => SqlFragments::applySet($text, $mode),
            $node instanceof SqlWhereNode => SqlFragments::applyWhere($text, $mode),
            default => SqlFragments::applyTrim(
                $text, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(), $mode,
            ),
        };
    }
}

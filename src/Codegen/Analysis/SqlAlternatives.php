<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Runtime\SqlHelper;

/** @internal Compile-time analysis only. Never execute these fragments. */
final class SqlAlternatives
{
    // Bound work on independent conditions. Unknown is safer than dropping an alternative.
    private const int LIMIT = 32;

    /**
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    public static function expand(array $nodes): ?array
    {
        $prefixes = [''];
        foreach ($nodes as $node) {
            if ($node instanceof SqlBindNode) {
                continue;
            }
            $suffixes = self::fragments($node);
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

    /** @return list<string>|null */
    private static function fragments(SqlNode $node): ?array
    {
        if ($node instanceof SqlTextNode) {
            return $node->getTextParams() === [] ? [$node->getSql()] : null;
        }
        if ($node instanceof SqlIfNode) {
            $body = self::expand($node->getChildren());
            return $body === null ? null : ['', ...$body];
        }
        if ($node instanceof SqlChooseNode) {
            $choices = self::expand($node->getOtherwise() ?? []);
            foreach ($node->getWhens() as $when) {
                $body = self::expand($when->getChildren());
                if ($choices === null || $body === null || count($choices) + count($body) > self::LIMIT) {
                    return null;
                }
                array_push($choices, ...$body);
            }
            return $choices;
        }
        if ($node instanceof SqlSetNode || $node instanceof SqlWhereNode || $node instanceof SqlTrimNode) {
            $body = self::expand($node->getChildren());
            return $body === null ? null : array_map(static fn(string $text): string => self::wrap($node, $text), $body);
        }
        // A foreach can have zero, one or many iterations. Its local bindings cannot prove an old key.
        return null;
    }

    public static function wrap(SqlSetNode|SqlWhereNode|SqlTrimNode $node, string $text): string
    {
        return match (true) {
            $node instanceof SqlSetNode => SqlHelper::applySet($text),
            $node instanceof SqlWhereNode => SqlHelper::applyWhere($text),
            default => SqlHelper::applyTrim(
                $text, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(),
            ),
        };
    }
}

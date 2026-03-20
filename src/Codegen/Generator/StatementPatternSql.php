<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;

final class StatementPatternSql
{
    public static function extractWhereClause(StatementIr $statement): ?string
    {
        if (preg_match('/\bwhere\b(.*)$/is', self::render($statement), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function extractSetClause(StatementIr $statement): ?string
    {
        if (preg_match('/\bset\b(.*?)(\bwhere\b|$)/is', self::render($statement), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    public static function render(StatementIr $statement): string
    {
        $sql = $statement->getSql();
        if ($sql !== '') {
            return $sql;
        }

        $nodes = $statement->getSqlNodes();
        if ($nodes === null) {
            return $sql;
        }

        $flattened = self::renderNodes($nodes);
        $normalized = preg_replace('/\s+/u', ' ', $flattened);

        return is_string($normalized) ? trim($normalized) : trim($flattened);
    }

    /**
     * @param SqlNode[] $nodes
     */
    private static function renderNodes(array $nodes): string
    {
        $parts = [];
        foreach ($nodes as $node) {
            $chunk = self::renderNode($node);
            if ($chunk === '') {
                continue;
            }
            $parts[] = $chunk;
        }

        return implode(' ', $parts);
    }

    private static function renderNode(SqlNode $node): string
    {
        if ($node instanceof SqlTextNode) {
            return $node->getSql();
        }

        if ($node instanceof SqlIfNode) {
            return self::renderNodes($node->getChildren());
        }

        if ($node instanceof SqlChooseNode) {
            $parts = [];
            foreach ($node->getWhens() as $when) {
                $parts[] = self::renderNodes($when->getChildren());
            }
            if ($node->getOtherwise() !== null) {
                $parts[] = self::renderNodes($node->getOtherwise());
            }

            return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
        }

        if ($node instanceof SqlTrimNode) {
            $parts = [];
            if (is_string($node->getPrefix()) && $node->getPrefix() !== '') {
                $parts[] = $node->getPrefix();
            }
            $body = self::renderNodes($node->getChildren());
            if ($body !== '') {
                $parts[] = $body;
            }
            if (is_string($node->getSuffix()) && $node->getSuffix() !== '') {
                $parts[] = $node->getSuffix();
            }

            return implode(' ', $parts);
        }

        if ($node instanceof SqlWhereNode) {
            $body = self::renderNodes($node->getChildren());
            return $body === '' ? '' : 'WHERE ' . $body;
        }

        if ($node instanceof SqlSetNode) {
            $body = self::renderNodes($node->getChildren());
            return $body === '' ? '' : 'SET ' . $body;
        }

        if ($node instanceof SqlForeachNode) {
            $parts = [];
            if (is_string($node->getOpen()) && $node->getOpen() !== '') {
                $parts[] = $node->getOpen();
            }
            $body = self::renderNodes($node->getChildren());
            if ($body !== '') {
                $parts[] = $body;
            }
            if (is_string($node->getSeparator()) && $node->getSeparator() !== '') {
                $parts[] = $node->getSeparator();
            }
            if (is_string($node->getClose()) && $node->getClose() !== '') {
                $parts[] = $node->getClose();
            }
            if ($node->getEmptySql() !== null) {
                $parts[] = $node->getEmptySql()->getSql();
            }

            return implode(' ', $parts);
        }

        if ($node instanceof SqlBindNode) {
            return '';
        }

        return '';
    }
}

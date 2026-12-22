<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\SqlInputCollector;
use Archetype\Codegen\Analysis\SqlTemplate;
use Archetype\Codegen\Dialect\UpsertDialect;
use Archetype\Codegen\Dialect\UpsertDialectResolver;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Util\Identifier;
use DOMElement;

/** @internal */
final class InsertOptionsParser
{
    use MapperParserHelpers;

    public const array ATTRIBUTES = [
        'keyProperty', 'keyFromParam', 'returning', 'resultMap', 'assignToParam',
        'upsert', 'upsertConflict', 'upsertUpdate',
    ];

    public function __construct(private readonly SqlNodeBuilder $sql) {}

    public function dialect(DOMElement $node): ?UpsertDialect
    {
        $value = $this->readOptionalNonEmptyAttribute($node, 'upsert');
        if ($value === null) {
            return null;
        }
        return UpsertDialectResolver::resolve($value)
            ?? throw new MappingException("Unsupported upsert dialect '{$value}' for <insert id=\"{$node->getAttribute('id')}\">");
    }

    /** @param array<string, string> $policyValues */
    public function parse(
        DOMElement $node,
        string $rawSql,
        ?DOMElement $selectKeyNode,
        ?string $textSubstitution,
        ?UpsertDialect $upsert,
        array $policyValues,
    ): InsertOptionsIr {
        $id = $node->getAttribute('id');
        $assignToParam = $this->readOptionalNonEmptyAttribute($node, 'assignToParam');

        $upsertConflictColumns = [];
        $upsertUpdateColumns = [];
        if ($upsert !== null) {
            $upsertConflictColumns = $this->parseIdentifierList(
                $this->readOptionalNonEmptyAttribute($node, 'upsertConflict'),
                'upsertConflict'
            );
            $upsertUpdateColumns = $this->parseIdentifierList(
                $node->getAttribute('upsertUpdate'),
                'upsertUpdate'
            );
        } elseif ($node->hasAttribute('upsertConflict') || $node->hasAttribute('upsertUpdate')) {
            throw new MappingException("upsertConflict/upsertUpdate require upsert for <insert id=\"{$id}\">");
        }

        $insertKeyProperty = $this->readOptionalAttribute($node, 'keyProperty');
        $insertKeyFromParam = $this->readOptionalAttribute($node, 'keyFromParam');
        $insertReturning = $this->readOptionalAttribute($node, 'returning');
        if ($selectKeyNode !== null && ($insertKeyFromParam !== null || $insertKeyProperty !== null || $insertReturning !== null)) {
            throw new MappingException('selectKey attributes on <insert> are not allowed when <selectKey> exists');
        }
        if ($insertReturning !== null) {
            $this->assertReturningValue($insertReturning);
            if ($upsert === null && SqlClauses::hasTopLevelReturning($rawSql, $this->sql->dialect?->lexerMode() ?? 'portable')) {
                throw new MappingException('returning attribute is not allowed when SQL already contains RETURNING');
            }
        }

        return new InsertOptionsIr(
            selectKey: $this->buildSelectKey($selectKeyNode, $textSubstitution, $insertKeyFromParam, $insertKeyProperty),
            returning: $insertReturning,
            assignToParam: $assignToParam,
            upsertDialect: $upsert?->name,
            upsertConflictColumns: $upsertConflictColumns,
            upsertUpdateColumns: $upsertUpdateColumns,
            policyValues: $policyValues,
        );
    }

    /** @return list<string> */
    private function parseIdentifierList(?string $raw, string $attribute): array
    {
        if ($raw === null) {
            return [];
        }
        $items = array_map('trim', explode(',', $raw));
        $items = array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
        if ($items === []) {
            return [];
        }
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            if (!Identifier::isValid($item)) {
                throw new MappingException("Invalid identifier '{$item}' in {$attribute}");
            }
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $result[] = $item;
        }
        return $result;
    }

    private function assertReturningValue(string $value): void
    {
        if ($value === '*') {
            return;
        }
        $parts = explode('.', $value);
        foreach ($parts as $part) {
            if ($part === '' || !Identifier::isValid($part)) {
                throw new MappingException("Invalid returning value: {$value}");
            }
        }
    }

    private function buildSelectKey(
        ?\DOMElement $selectKeyNode,
        ?string $effectiveTextSubstitution,
        ?string $insertKeyFromParam,
        ?string $insertKeyProperty,
    ): ?SelectKeyIr {
        if ($selectKeyNode !== null) {
            return $this->parseSelectKey($selectKeyNode, $effectiveTextSubstitution);
        }
        if ($insertKeyFromParam === null && $insertKeyProperty === null) {
            return null;
        }
        return new SelectKeyIr('', keyProperty: $insertKeyProperty, keyFromParam: $insertKeyFromParam);
    }

    private function parseSelectKey(DOMElement $node, ?string $textSubstitution): SelectKeyIr
    {
        $this->assertAllowedAttributes($node, ['order', 'resultType', 'keyProperty', 'keyFromParam']);
        $order = strtoupper($this->readOptionalAttribute($node, 'order') ?? SelectKeyIr::ORDER_AFTER);
        if ($order !== SelectKeyIr::ORDER_AFTER) {
            throw new MappingException("Unsupported selectKey order: {$order}");
        }

        $resultType = $this->readOptionalAttribute($node, 'resultType');
        if ($resultType !== null && !in_array($resultType, ['int', 'string'], true)) {
            throw new MappingException("Unsupported selectKey resultType: {$resultType}");
        }

        $keyProperty = $this->readOptionalAttribute($node, 'keyProperty');
        $keyFromParam = $this->readOptionalAttribute($node, 'keyFromParam');

        $skNodes = $this->sql->buildSqlNodes($node, allowDynamic: false);
        $sql = SqlTemplate::staticSql($skNodes, $this->sql->dialect?->lexerMode())
            ?? throw new MappingException('selectKey requires static SQL');

        if ($keyFromParam !== null) {
            if ($sql !== '') {
                throw new MappingException('selectKey with keyFromParam must be empty');
            }
            return new SelectKeyIr('', $order, $resultType, keyProperty: $keyProperty, keyFromParam: $keyFromParam);
        }

        if ($sql === '') {
            throw new MappingException('Empty SQL in <selectKey>');
        }

        $inputs = SqlInputCollector::collect($skNodes);
        if ($inputs->hasText && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MappingException('Text substitution ${...} is not allowed');
        }

        return new SelectKeyIr($sql, $order, $resultType, $inputs, $keyProperty);
    }
}

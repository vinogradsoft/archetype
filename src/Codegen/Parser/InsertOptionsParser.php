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
use Archetype\Codegen\Runtime\SqlClauses;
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
        return UpsertDialectResolver::resolve($value, $this->sql->dialect)
            ?? throw new MappingException("Unsupported upsert dialect '{$value}' for <insert id=\"{$node->getAttribute('id')}\">");
    }

    public function parse(
        DOMElement $node,
        ?string $resultMapId,
        string $rawSql,
        ?DOMElement $selectKeyNode,
        ?string $bulkParam,
        ?string $textSubstitution,
        ?UpsertDialect $upsert,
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
            if ($upsertConflictColumns === []) {
                throw new MappingException("upsertConflict requires at least one column for <insert id=\"{$id}\">");
            }
            $upsertUpdateColumns = $this->parseIdentifierList(
                $node->getAttribute('upsertUpdate'),
                'upsertUpdate'
            );
        } elseif ($node->hasAttribute('upsertConflict') || $node->hasAttribute('upsertUpdate')) {
            throw new MappingException("upsertConflict/upsertUpdate require upsert for <insert id=\"{$id}\">");
        }

        $insertKeyProperty = trim($node->getAttribute('keyProperty')) ?: null;
        $insertKeyFromParam = trim($node->getAttribute('keyFromParam')) ?: null;
        $insertReturning = trim($node->getAttribute('returning')) ?: null;
        if ($selectKeyNode !== null && ($insertKeyFromParam !== null || $insertKeyProperty !== null || $insertReturning !== null)) {
            throw new MappingException('selectKey attributes on <insert> are not allowed when <selectKey> exists');
        }
        if ($insertReturning !== null && $insertKeyFromParam !== null) {
            throw new MappingException('returning cannot be combined with keyFromParam');
        }
        if ($insertReturning !== null) {
            $this->assertReturningValue($insertReturning);
            if (SqlClauses::hasTopLevelReturning($rawSql, $upsert?->syntax->lexerMode() ?? $this->sql->dialect?->lexerMode() ?? 'portable')) {
                throw new MappingException('returning attribute is not allowed when SQL already contains RETURNING');
            }
            if ($insertReturning === '*' && $insertKeyProperty !== null) {
                throw new MappingException('returning "*" cannot be combined with keyProperty');
            }
        }
        if ($resultMapId !== null && $insertReturning !== '*') {
            throw new MappingException('resultMap is only allowed for insert with returning="*"');
        }
        if ($assignToParam !== null && ($insertReturning !== '*' || $resultMapId === null)) {
            throw new MappingException('assignToParam requires returning="*" and resultMap');
        }
        $hasKey = $selectKeyNode !== null || $insertKeyProperty !== null || $insertKeyFromParam !== null;
        if ($bulkParam !== null) {
            if ($insertReturning !== null) {
                throw new MappingException('bulk insert is not compatible with returning');
            }
            if ($hasKey) {
                throw new MappingException('bulk insert is not compatible with selectKey/keyProperty/keyFromParam');
            }
        }
        if ($upsert !== null) {
            if ($hasKey) {
                throw new MappingException('upsert is not compatible with selectKey/keyProperty/keyFromParam');
            }
            if ($insertReturning !== null && !$upsert->supportsReturning) {
                throw new MappingException('returning with upsert is supported only for upsert="pg"');
            }
        }

        return new InsertOptionsIr(
            selectKey: $this->buildSelectKey($selectKeyNode, $textSubstitution, $insertKeyFromParam, $insertKeyProperty),
            returning: $insertReturning,
            assignToParam: $assignToParam,
            upsertDialect: $upsert?->name,
            upsertConflictColumns: $upsertConflictColumns,
            upsertUpdateColumns: $upsertUpdateColumns,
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
            if (!$this->isValidIdentifier($item)) {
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
            if ($part === '' || !$this->isValidIdentifier($part)) {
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
        if ($insertKeyFromParam !== null) {
            return new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, $insertKeyFromParam);
        }
        if ($insertKeyProperty !== null) {
            return new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, null);
        }
        return null;
    }

    private function parseSelectKey(DOMElement $node, ?string $textSubstitution): SelectKeyIr
    {
        $this->assertAllowedAttributes($node, ['order', 'resultType', 'keyProperty', 'keyFromParam']);
        $order = strtoupper($node->getAttribute('order') ?: SelectKeyIr::ORDER_AFTER);
        if ($order !== SelectKeyIr::ORDER_AFTER) {
            throw new MappingException("Unsupported selectKey order: {$order}");
        }

        $resultType = trim($node->getAttribute('resultType')) ?: null;
        if ($resultType !== null && !in_array($resultType, ['int', 'string'], true)) {
            throw new MappingException("Unsupported selectKey resultType: {$resultType}");
        }

        $keyProperty = trim($node->getAttribute('keyProperty')) ?: null;
        $keyFromParam = trim($node->getAttribute('keyFromParam')) ?: null;

        $skNodes = $this->sql->buildSqlNodes($node, allowDynamic: false);
        $sql = SqlTemplate::staticSql($skNodes, $this->sql->dialect?->lexerMode())
            ?? throw new MappingException('selectKey requires static SQL');

        if ($keyFromParam !== null) {
            if ($sql !== '') {
                throw new MappingException('selectKey with keyFromParam must be empty');
            }
            return new SelectKeyIr('', $order, $resultType, [], [], $keyProperty, null, $keyFromParam);
        }

        if ($sql === '') {
            throw new MappingException('Empty SQL in <selectKey>');
        }

        $inputs = SqlInputCollector::collect($skNodes);
        if ($inputs['hasText'] && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MappingException('Text substitution ${...} is not allowed');
        }

        return new SelectKeyIr($sql, $order, $resultType, $inputs['params'], $inputs['textParams'], $keyProperty);
    }
}

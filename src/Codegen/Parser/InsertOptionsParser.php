<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Runtime\SqlHelper;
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

    public function parse(
        DOMElement $node,
        ?string $resultMapId,
        string $rawSql,
        ?DOMElement $selectKeyNode,
        ?string $bulkParam,
        ?string $textSubstitution,
    ): InsertOptionsIr {
        $id = $node->getAttribute('id');
        $assignToParam = $this->readOptionalNonEmptyAttribute($node, 'assignToParam');

        $upsertDialect = null;
        $upsertConflictColumns = [];
        $upsertUpdateColumns = [];
        $upsertRaw = $this->readOptionalNonEmptyAttribute($node, 'upsert');
        if ($upsertRaw !== null) {
            $upsertDialect = $this->normalizeUpsertDialect($upsertRaw, $id);
            $upsertConflictColumns = $this->parseIdentifierList(
                $this->readOptionalNonEmptyAttribute($node, 'upsertConflict'),
                'upsertConflict'
            );
            if ($upsertConflictColumns === []) {
                throw new MapperParseException("upsertConflict requires at least one column for <insert id=\"{$id}\">");
            }
            $upsertUpdateColumns = $this->parseIdentifierList(
                $this->readOptionalNonEmptyAttribute($node, 'upsertUpdate'),
                'upsertUpdate'
            );
        } elseif ($node->hasAttribute('upsertConflict') || $node->hasAttribute('upsertUpdate')) {
            throw new MapperParseException("upsertConflict/upsertUpdate require upsert for <insert id=\"{$id}\">");
        }

        $insertKeyProperty = trim($node->getAttribute('keyProperty')) ?: null;
        $insertKeyFromParam = trim($node->getAttribute('keyFromParam')) ?: null;
        $insertReturning = trim($node->getAttribute('returning')) ?: null;
        if ($selectKeyNode !== null && ($insertKeyFromParam !== null || $insertKeyProperty !== null || $insertReturning !== null)) {
            throw new MapperParseException('selectKey attributes on <insert> are not allowed when <selectKey> exists');
        }
        if ($insertReturning !== null && $insertKeyFromParam !== null) {
            throw new MapperParseException('returning cannot be combined with keyFromParam');
        }
        if ($insertReturning !== null) {
            $this->assertReturningValue($insertReturning);
            if (SqlHelper::hasTopLevelReturning($rawSql)) {
                throw new MapperParseException('returning attribute is not allowed when SQL already contains RETURNING');
            }
            if ($insertReturning === '*' && $insertKeyProperty !== null) {
                throw new MapperParseException('returning "*" cannot be combined with keyProperty');
            }
        }
        if ($resultMapId !== null && $insertReturning !== '*') {
            throw new MapperParseException('resultMap is only allowed for insert with returning="*"');
        }
        if ($assignToParam !== null && ($insertReturning !== '*' || $resultMapId === null)) {
            throw new MapperParseException('assignToParam requires returning="*" and resultMap');
        }
        $hasKey = $selectKeyNode !== null || $insertKeyProperty !== null || $insertKeyFromParam !== null;
        if ($bulkParam !== null) {
            if ($insertReturning !== null) {
                throw new MapperParseException('bulk insert is not compatible with returning');
            }
            if ($hasKey) {
                throw new MapperParseException('bulk insert is not compatible with selectKey/keyProperty/keyFromParam');
            }
        }
        if ($upsertDialect !== null) {
            if ($hasKey) {
                throw new MapperParseException('upsert is not compatible with selectKey/keyProperty/keyFromParam');
            }
            if ($insertReturning !== null && $upsertDialect !== 'pg') {
                throw new MapperParseException('returning with upsert is supported only for upsert="pg"');
            }
        }

        return new InsertOptionsIr(
            selectKey: $this->buildSelectKey($selectKeyNode, $textSubstitution, $insertKeyFromParam, $insertKeyProperty),
            returning: $insertReturning,
            assignToParam: $assignToParam,
            upsertDialect: $upsertDialect,
            upsertConflictColumns: $upsertConflictColumns,
            upsertUpdateColumns: $upsertUpdateColumns,
        );
    }

    /** @return 'pg'|'mysql' */
    private function normalizeUpsertDialect(string $value, string $statementId): string
    {
        $normalized = strtolower(str_replace('-', '_', trim($value)));
        return match ($normalized) {
            'pg', 'postgres', 'postgresql' => 'pg',
            'mysql', 'mariadb' => 'mysql',
            default => throw new MapperParseException(
                "Unsupported upsert dialect '{$value}' for <insert id=\"{$statementId}\">"
            ),
        };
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
                throw new MapperParseException("Invalid identifier '{$item}' in {$attribute}");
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
                throw new MapperParseException("Invalid returning value: {$value}");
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
            throw new MapperParseException("Unsupported selectKey order: {$order}");
        }

        $resultType = trim($node->getAttribute('resultType')) ?: null;
        if ($resultType !== null && !in_array($resultType, ['int', 'string'], true)) {
            throw new MapperParseException("Unsupported selectKey resultType: {$resultType}");
        }

        $keyProperty = trim($node->getAttribute('keyProperty')) ?: null;
        $keyFromParam = trim($node->getAttribute('keyFromParam')) ?: null;

        $skNodes = $this->sql->buildSqlNodes($node, allowDynamic: false);
        $sql = $this->sql->tryRenderStaticSql($skNodes)
            ?? throw new MapperParseException('selectKey requires static SQL');

        if ($keyFromParam !== null) {
            if ($sql !== '') {
                throw new MapperParseException('selectKey with keyFromParam must be empty');
            }
            return new SelectKeyIr('', $order, $resultType, [], [], $keyProperty, null, $keyFromParam);
        }

        if ($sql === '') {
            throw new MapperParseException('Empty SQL in <selectKey>');
        }

        $inputs = $this->sql->collectSqlNodeParams($skNodes);
        if ($inputs['hasText'] && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MapperParseException('Text substitution ${...} is not allowed');
        }

        return new SelectKeyIr($sql, $order, $resultType, $inputs['params'], $inputs['textParams'], $keyProperty);
    }
}

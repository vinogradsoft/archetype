<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

use Archetype\Codegen\Ir\Sql\SqlNode;

/** @internal A complete declaration. Only the linker can supply the remaining method and key bindings. */
final class StatementIr
{
    use SealableIr;

    public const string KIND_SELECT = 'select';
    public const string KIND_INSERT = 'insert';
    public const string KIND_UPDATE = 'update';
    public const string KIND_DELETE = 'delete';

    public readonly ?SelectOptionsIr $select;
    public readonly ?UpdateOptionsIr $update;
    public private(set) ?InsertOptionsIr $insert;
    public private(set) ?WriteOptionsIr $write;
    public private(set) ?MethodSignatureIr $signature = null;

    /** @param list<SqlNode>|null $sqlNodes */
    public function __construct(
        public readonly string $kind,
        public readonly string $id,
        public readonly string $sql,
        public readonly string $client = 'default',
        public readonly ?string $resultMapId = null,
        ?SelectOptionsIr $select = null,
        ?InsertOptionsIr $insert = null,
        ?UpdateOptionsIr $update = null,
        ?WriteOptionsIr $write = null,
        public readonly ?string $profile = null,
        public readonly SqlInputsIr $inputs = new SqlInputsIr(),
        public readonly ?array $sqlNodes = null,
        public readonly ?string $textSubstitution = null,
        public readonly ?string $tenantColumn = null,
        public readonly ?string $tenantParam = null,
    ) {
        $valid = match ($kind) {
            self::KIND_SELECT => $insert === null && $update === null && $write === null,
            self::KIND_INSERT => $select === null && $update === null,
            self::KIND_UPDATE => $select === null && $insert === null && $resultMapId === null,
            self::KIND_DELETE => $select === null && $insert === null && $update === null
                && $resultMapId === null && $write?->auditActorParam === null,
            default => false,
        };
        if (!$valid) {
            throw new \InvalidArgumentException("Statement options do not match {$kind} '{$id}'");
        }
        if ($resultMapId !== null && $select?->resultType !== null) {
            throw new \InvalidArgumentException('resultType cannot be combined with resultMap');
        }
        if ($kind === self::KIND_INSERT && $resultMapId !== null && $insert?->returning !== '*') {
            throw new \InvalidArgumentException('resultMap is only allowed for insert with returning="*"');
        }
        if ($insert?->assignToParam !== null && ($insert->returning !== '*' || $resultMapId === null)) {
            throw new \InvalidArgumentException('assignToParam requires returning="*" and resultMap');
        }
        if ($insert?->upsert !== null && $sqlNodes !== null) {
            throw new \InvalidArgumentException('upsert is not supported with dynamic SQL');
        }
        if ($insert?->upsert !== null && ($inputs->hasText || $inputs->textParams !== [])) {
            throw new \InvalidArgumentException('upsert is not supported with text substitution');
        }
        if ($write?->bulkParam !== null && $insert?->returning !== null) {
            throw new \InvalidArgumentException('bulk insert is not compatible with returning');
        }
        if ($write?->bulkParam !== null && $insert?->selectKey !== null) {
            throw new \InvalidArgumentException('bulk insert is not compatible with selectKey/keyProperty/keyFromParam');
        }
        $this->select = $kind === self::KIND_SELECT ? $select ?? new SelectOptionsIr() : null;
        $this->insert = $kind === self::KIND_INSERT ? $insert ?? new InsertOptionsIr() : null;
        $this->update = $kind === self::KIND_UPDATE ? $update ?? new UpdateOptionsIr() : null;
        $this->write = $kind === self::KIND_SELECT ? null : $write ?? new WriteOptionsIr();
    }

    public function bindSignature(MethodSignatureIr $signature): void
    {
        $this->assertMutable();
        $this->signature = $signature;
    }

    public function bindSelectKey(SelectKeyIr $key): void
    {
        $this->assertMutable();
        if ($this->insert?->selectKey === null) {
            throw new \LogicException("Missing selectKey in '{$this->id}'");
        }
        $this->insert = $this->insert->withSelectKey($key);
    }

    public function bindWriteParam(string $argument): void
    {
        $this->assertMutable();
        $write = $this->write ?? throw new \LogicException("Missing write options in '{$this->id}'");
        $this->write = $write->withWriteParam($argument);
    }

    public function isDynamic(): bool
    {
        return $this->sqlNodes !== null;
    }

    /** Optional soft deletion and provider scopes are decided when the method is called. */
    public function hasSqlPolicy(bool $includeRuntime = true): bool
    {
        return $this->tenantParam !== null || ($this->select->globalFilters ?? []) !== []
            || ($this->select?->softDeleteColumn !== null && ($includeRuntime || $this->select->withDeletedParam === null))
            || ($includeRuntime && $this->select?->policyScopeParam !== null)
            || ($this->insert->policyValues ?? []) !== [] || ($this->update->auditAssignments ?? []) !== [];
    }

    public function requiresLastInsertId(): bool
    {
        if ($this->insert === null || $this->insert->returning !== null) {
            return false;
        }
        $key = $this->insert->selectKey;
        if ($key !== null) {
            return $key->keyFromParam === null && $key->sql === '';
        }
        $type = $this->getReturnType();
        return $type === 'int' || $type === 'string';
    }

    public function hasWriteContext(): bool
    {
        return $this->write !== null && ($this->tenantParam !== null || $this->write->auditActorParam !== null);
    }

    public function hasFieldMask(): bool
    {
        return $this->kind === self::KIND_UPDATE && $this->tenantParam !== 'fields' && $this->write?->auditActorParam !== 'fields'
            && in_array('fields', $this->getParamOrder(), true);
    }

    /** @return list<string> The declared order wins over SQL encounter order. */
    public function getParamOrder(): array
    {
        if ($this->signature !== null) {
            return array_keys($this->signature->parameters);
        }
        $key = $this->insert?->selectKey;
        $names = [
            ...$this->inputs->params,
            ...$this->inputs->textParams,
            ...$this->inputs->testParams,
            ...array_keys($this->inputs->foreachCollections),
            ...$this->inputs->bindParams,
            $this->write?->bulkParam,
            $this->tenantParam,
            $this->write?->auditActorParam,
            $this->select?->withDeletedParam,
            $this->select?->policyScopeParam,
            ...($key->inputs->params ?? []),
            ...($key->inputs->textParams ?? []),
            $key?->keyFromParam,
        ];
        $ordered = [];
        foreach ($names as $name) {
            if ($name !== null) {
                $ordered[explode('.', $name, 2)[0]] = true;
            }
        }
        return array_keys($ordered);
    }

    public function getReturnType(): ?string
    {
        return $this->signature !== null ? $this->signature->returnType->name : $this->select?->resultType;
    }
}

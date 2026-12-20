<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\StatementIr;

/** A selected method. Its PHP argument order is independent of each SQL variant's bindings. */
abstract readonly class CompiledStatement
{
    public string $id;
    public string $kind;
    public string $client;
    public ?string $profile;
    public ?MethodSignatureIr $signature;
    /** @var string[] */
    public array $parameterOrder;
    public ?string $returnType;
    public bool $allowsNull;
    /** @var string[] */
    public array $bindNames;
    public ?string $textSubstitution;
    public ?string $tenantColumn;
    public ?string $tenantParam;

    protected function __construct(
        StatementIr $statement,
        public ParameterBindingPlan $bindings,
        public SqlPlan $sql,
    ) {
        $this->id = $statement->getId();
        $this->kind = $statement->getKind();
        $this->client = $statement->getClient();
        $this->profile = $statement->getProfile();
        $this->signature = $statement->getMethodSignature();
        $this->parameterOrder = $statement->getParamOrder();
        $this->returnType = $statement->getReturnType();
        $this->allowsNull = $statement->returnAllowsNull();
        $this->bindNames = $statement->getBindNames();
        $this->textSubstitution = $statement->getTextSubstitution();
        $this->tenantColumn = $statement->getTenantColumn();
        $this->tenantParam = $statement->getTenantParam();
    }
}

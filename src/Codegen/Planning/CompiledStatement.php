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
        $this->id = $statement->id;
        $this->kind = $statement->kind;
        $this->client = $statement->client;
        $this->profile = $statement->profile;
        $this->signature = $statement->signature;
        $this->parameterOrder = $statement->getParamOrder();
        $this->returnType = $statement->getReturnType();
        $this->allowsNull = $statement->signature->returnType->allowsNull ?? false;
        $this->bindNames = $statement->inputs->bindNames;
        $this->textSubstitution = $statement->textSubstitution;
        $this->tenantColumn = $statement->tenantColumn;
        $this->tenantParam = $statement->tenantParam;
    }
}

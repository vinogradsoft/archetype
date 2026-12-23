<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Planning\ParameterBindingPlan;

/** @internal Inputs and PHP locals shared by SQL construction and execution in one DataAccess method. */
final readonly class ParamContext
{
    public string $client;
    public string $sql;
    public string $bind;
    public string $syntax;

    /** @param array<string, string> $paramKeyMap */
    public function __construct(
        public MethodScope $scope,
        public ParameterBindingPlan $bindings,
        public array $paramKeyMap,
    ) {
        $this->client = $scope->fresh('client');
        $this->sql = $scope->fresh('sql');
        $this->bind = $scope->fresh('bind');
        $this->syntax = $scope->fresh('__syntax');
    }

    public function conversion(int $slot): string
    {
        return $this->scope->local('__converted' . $slot);
    }

    public function sharedValue(string $path, int $owner = 0): ?string
    {
        $slot = $this->bindings->conversions[$owner][$path] ?? null;
        return $slot === null ? null : $this->conversion($slot);
    }
}

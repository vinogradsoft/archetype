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

    /** @var array<int|string, string> Raw input local by shared conversion slot or unshared path. */
    private array $rawKeys;

    /**
     * @param array<string, string> $paramKeyMap
     * @param array<string, string> $convertedKeys
     */
    public function __construct(
        public MethodScope $scope,
        public ParameterBindingPlan $bindings,
        public array $paramKeyMap,
        array $convertedKeys = [],
    ) {
        $this->client = $scope->fresh('client');
        $this->sql = $scope->fresh('sql');
        $this->bind = $scope->fresh('bind');
        $this->syntax = $scope->fresh('__syntax');
        $raw = [];
        foreach ($convertedKeys as $path) {
            $raw[$bindings->conversions[0][$path] ?? $path] ??= $scope->fresh('__rawKey' . count($raw));
        }
        $this->rawKeys = $raw;
    }

    public function rawKey(string $path): ?string
    {
        return $this->rawKeys[$this->bindings->conversions[0][$path] ?? $path] ?? null;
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

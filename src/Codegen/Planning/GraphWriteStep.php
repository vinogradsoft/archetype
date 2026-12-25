<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal A statement in signature order. Both UPDATE modes share its inputs. */
final readonly class GraphWriteStep
{
    /**
     * @param array<string, GraphArgument|string> $arguments Parameter to special argument or property path.
     * @param array<string, true>|null $mask
     */
    public function __construct(
        public string $statementId,
        public bool $viaMapper,
        public string $method,
        public array $arguments,
        public ?array $mask,
        public bool $restrictPartialMask,
        public bool $checkSnapshot,
        public bool $checkRowCount,
        public ?PropertyAssignment $version,
        public ?GraphPolicyPlan $policy,
    ) {}
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal $standard is the primary or sole variant. A second variant exists only in automatic mode. */
final readonly class SqlPlan
{
    /** @param array<string, string> $keys Mapper input path => SQL key. */
    public function __construct(
        public array $keys,
        public SqlVariant $standard,
        public ?SqlVariant $mysql = null,
        public ?self $selectKey = null,
        public ?string $lock = null,
        public ?string $shareMode = null,
    ) {}

    public function forClient(bool $mysql): SqlVariant
    {
        return $mysql && $this->mysql !== null ? $this->mysql : $this->standard;
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\ParameterBindingPlan;
use Archetype\Codegen\Ir\StatementIr;

/** @internal PHP variable names for a statement, including names that overlap generated temporaries. */
final readonly class ParamContext
{
    /** @var array<string, string> */
    private array $aliases;
    /** @var array<string, true> */
    private array $arguments;

    /** @param array<string, string> $paramKeyMap */
    public function __construct(
        StatementIr $statement,
        public ParameterBindingPlan $bindings,
        public array $paramKeyMap,
    ) {
        $this->arguments = array_fill_keys($statement->getParamOrder(), true);
        $declared = $this->arguments + array_fill_keys($statement->getBindNames(), true);
        $aliases = [];
        $index = 0;
        foreach ($declared as $name => $_) {
            if (!str_starts_with($name, '__')
                && !preg_match('/^(?:client|sql|bind|parts|k|v|criteriaResult|paginationResult|(?:bindItems|items|joined|empty|key|sql|parts|bind)\d+)$/D', $name)) {
                continue;
            }
            do {
                $alias = '__arg' . ++$index;
            } while (isset($declared[$alias]));
            $aliases[$name] = '$' . $alias;
        }
        $this->aliases = $aliases;
    }

    public function variable(string $name): string
    {
        return $this->aliases[$name] ?? '$' . $name;
    }

    /** @return list<string> */
    public function captureParameters(): array
    {
        $lines = [];
        foreach ($this->aliases as $name => $alias) {
            if (isset($this->arguments[$name])) {
                $lines[] = $alias . ' = $' . $name . ';';
            }
        }
        return $lines;
    }
}

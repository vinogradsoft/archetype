<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Php\PhpMethodSignature;
use Archetype\Codegen\Planning\ParameterBindingPlan;

/** @internal Immutable inputs shared by the generated methods for one statement. */
final readonly class StatementParameters
{
    public string $declaration;
    public string $arguments;

    /** @param string[] $names */
    public function __construct(
        private array $names,
        private ?MethodSignatureIr $signature,
        ?ParameterBindingPlan $bindings = null,
    ) {
        $this->declaration = $this->signature->declaration
            ?? implode(', ', array_map(static function (string $name) use ($bindings): string {
                $type = $bindings?->input($name)->type?->className();
                return ($type === null ? 'mixed' : '\\' . $type) . ' $' . $name;
            }, $names));
        $this->arguments = $this->forward([]);
    }

    /** @param array<string, string> $variables Local variables to forward in place of particular inputs. */
    public function forward(array $variables): string
    {
        return PhpMethodSignature::arguments($this->names, $this->signature->variadic ?? false, $variables);
    }

    /**
     * A computed value passed by reference needs a PHP variable. Evaluate earlier
     * getters first, then leave remaining expressions directly in the call.
     *
     * @param array<string, string> $variables Arguments that already have a variable.
     * @param array<string, string> $expressions Computed arguments in signature order.
     * @return array{list<string>, string} Setup lines and the positional argument list.
     */
    public function graphArguments(MethodScope $scope, array $variables, array $expressions): array
    {
        $pending = array_intersect_key($this->signature->references ?? [], $expressions);
        $setup = [];
        foreach ($expressions as $name => $value) {
            if ($pending === []) {
                break;
            }
            $variable = $scope->fresh('__arg_' . $name);
            $setup[] = "{$variable} = {$value};";
            $variables[$name] = $variable;
            unset($pending[$name]);
        }
        return [$setup, $this->forward($variables + $expressions)];
    }

    /** @param string[] $bindings Additional XML names reserved in this method. */
    public function scope(array $bindings = []): MethodScope
    {
        return new MethodScope($bindings === [] ? $this->names : [...$this->names, ...$bindings]);
    }
}

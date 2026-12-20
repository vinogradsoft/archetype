<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\MethodScope;

/** @internal Generate the cursor lifetime boundary shared by scalar and mapped streams. */
final class StreamMethodRenderer
{
    /**
     * Execute the query immediately. A bound closure or use() would retain the mapper or
     * cursor after exhaustion. Move arguments to locals before mapping so that exceptions
     * with zend.exception_ignore_args=0 cannot keep these resources in the stack trace.
     *
     * @param array<string, array{string, string}> $dependencies Local name to [type, expression].
     */
    public static function render(
        MethodScope $scope,
        string $header,
        string $source,
        string $loop,
        array $dependencies = [],
    ): string {
        $inputs = ['data' => ['iterable', $source]] + $dependencies;
        $parameters = $arguments = $slots = [];
        $locals = new CodeWriter(baseIndent: 12);
        foreach ($inputs as $local => [$type, $expression]) {
            $slot = $scope->fresh($local . 'Arg');
            $parameters[] = $type . ' ' . $slot;
            $arguments[] = $expression;
            $slots[] = $slot;
            $locals->line("{$scope->local($local)} = {$slot};");
        }
        $locals->line('unset(' . implode(', ', $slots) . ');');
        $setup = $locals->toString();
        $params = implode(', ', $parameters);
        $values = implode(', ', $arguments);
        return <<<PHP
{$header}
        return (static function ({$params}): iterable {
{$setup}
{$loop}
        })({$values});
    }
PHP;
    }
}

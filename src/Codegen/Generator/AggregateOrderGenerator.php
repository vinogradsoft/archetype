<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\AggregateOrderPlan;
use Archetype\Mapper\MapperRegistry;

final readonly class AggregateOrderGenerator
{
    public function __construct(private GeneratorContext $context, private PhpClassWriter $classes) {}

    /** @return array<string, string> */
    public function render(AggregateOrderPlan $order): array
    {
        if ($order->priorities === []) {
            return [];
        }
        $map = $this->context->renderArrayLiteral($order->priorities, 4);
        $body = <<<PHP
    public const MAP = {$map};

    public static function apply(MapperRegistry \$registry): void
    {
        \$registry->setAggregateOrder(self::MAP);
    }
PHP;
        return [
            $this->context->psr0Path($order->className) => $this->classes->render(
                $this->context->namespaceOf($order->className),
                $this->context->classNameOf($order->className),
                $body,
                imports: [MapperRegistry::class],
            ),
        ];
    }
}

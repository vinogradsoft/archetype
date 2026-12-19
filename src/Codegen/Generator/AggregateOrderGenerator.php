<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\AggregateOrderPlan;
use Archetype\Mapper\MapperRegistry;

final readonly class AggregateOrderGenerator
{
    public function __construct(private PhpClassWriter $classes) {}

    /** @return array<string, string> */
    public function render(AggregateOrderPlan $order): array
    {
        if ($order->priorities === []) {
            return [];
        }
        $map = PhpLiteral::renderArrayLiteral($order->priorities, 4);
        $body = <<<PHP
    public const MAP = {$map};

    public static function apply(MapperRegistry \$registry): void
    {
        \$registry->setAggregateOrder(self::MAP);
    }
PHP;
        return [
            GeneratedNames::psr0Path($order->className) => $this->classes->render(
                GeneratedNames::namespaceOf($order->className),
                GeneratedNames::shortClass($order->className),
                $body,
                imports: [MapperRegistry::class],
            ),
        ];
    }
}

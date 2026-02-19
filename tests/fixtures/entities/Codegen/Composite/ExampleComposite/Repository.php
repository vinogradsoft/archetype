<?php
declare(strict_types=1);

namespace Archetype\Codegen\Composite\ExampleComposite;

interface Repository
{
    public function getOrderLine(int $orderId, int $lineId): OrderLine;

    public function updateOrderLine(OrderLine $line): void;
}

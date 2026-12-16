<?php
declare(strict_types=1);

namespace Archetype\Codegen\Composite\ExampleComposite;

final class OrderLine
{
    private string $orderId;
    private string $lineId;
    public int $qty;
}

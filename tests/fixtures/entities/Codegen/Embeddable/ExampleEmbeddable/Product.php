<?php
declare(strict_types=1);

namespace Archetype\Codegen\Embeddable\ExampleEmbeddable;

final class Product
{
    private int $id;
    private string $name;
    private ?Money $price = null;
}

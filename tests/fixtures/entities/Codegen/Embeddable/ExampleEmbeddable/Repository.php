<?php
declare(strict_types=1);

namespace Archetype\Codegen\Embeddable\ExampleEmbeddable;

interface Repository
{
    public function getProduct(int $id): Product;

    public function updateProduct(
        Product $product,
        array $fields
    ): void;
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Embeddable\ExampleEmbeddable;

final class Money
{
    public function __construct(
        private int $amount,
        private string $currency
    ) {}
}

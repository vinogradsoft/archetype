<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\HybridDup', xml: 'hybrid/hybrid-order-mapper.xml')]
interface HybridDuplicateRepository
{
    #[Select(sql: 'SELECT 1 FROM orders WHERE status = #{status}')]
    public function search(string $status): array;
}

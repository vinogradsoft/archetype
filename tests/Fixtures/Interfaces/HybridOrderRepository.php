<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\HybridOrder', xml: 'hybrid/hybrid-order-mapper.xml')]
interface HybridOrderRepository
{
    // Defined in XML (search with resultMap)
    public function search(string $status): array;

    #[Select(sql: 'SELECT COUNT(*) FROM orders')]
    public function countAll(): int;

    #[Insert(sql: 'INSERT INTO orders (user_id) VALUES (#{userId})')]
    public function create(int $userId): void;
}

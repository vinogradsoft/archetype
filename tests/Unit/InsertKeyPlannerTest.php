<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratedNames;
use Archetype\Codegen\Generator\Planner\InsertKeyPlanner;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use PHPUnit\Framework\TestCase;

final class InsertKeyPlannerTest extends TestCase
{
    public function testGeneratedNamesPreserveCaseAndExplicitOverrides(): void
    {
        self::assertSame('TenantURLId', GeneratedNames::studly('tenant_URL-id'));
        self::assertSame('loadTenantURLId', GeneratedNames::lazyLoader('tenant_URL-id'));
        self::assertSame('getTenantId', GeneratedNames::getter('tenant_id'));
        self::assertSame('setTenantId', GeneratedNames::setter('tenant_id'));
        self::assertSame('readID', GeneratedNames::getter('tenant_id', 'readID'));
        self::assertSame('populateID', GeneratedNames::setter('tenant_id', 'populateID'));
    }

    public function testReversibleKeyPlansNeedOnlyMappingInformation(): void
    {
        $mapper = new MapperIr('App\Orders');
        $map = new ResultMapIr('Order', InsertKeyTarget::class, assignAccess: 'setter');
        $map->addField(new FieldMapIr(
            'id', 'external_id', 'id', readAccess: 'getter', writeAccess: 'setter',
            getter: 'getOrderId', setter: 'setOrderId',
        ));
        $accessors = ['setter' => 'setOrderId', 'rollbackGetter' => 'getOrderId', 'verify' => true];
        self::assertSame($accessors, InsertKeyPlanner::plan($mapper, $map, InsertKeyTarget::class, 'order_id', false));
        self::assertSame($accessors, InsertKeyPlanner::plan($mapper, $map, InsertKeyTarget::class, 'external_id', true));
        self::assertSame(
            ['setter' => null, 'rollbackGetter' => null, 'verify' => false],
            InsertKeyPlanner::plan($mapper, null, InsertKeyTarget::class, 'id', false),
        );
    }
}

final class InsertKeyTarget
{
    public ?int $id = null;

    public function getOrderId(): ?int
    {
        return $this->id;
    }

    public function setOrderId(?int $value): void
    {
        $this->id = $value;
    }
}

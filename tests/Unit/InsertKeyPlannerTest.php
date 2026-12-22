<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\InsertKeyPlan;
use Archetype\Codegen\Planning\InsertKeyPlanner;
use Archetype\Codegen\Planning\PropertyAssignment;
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
        self::assertEquals(
            new InsertKeyPlan(new PropertyAssignment('order_id', 'setOrderId'), $map, 'getOrderId', true),
            InsertKeyPlanner::plan($mapper, $map, InsertKeyTarget::class, 'order_id', false),
        );
        self::assertEquals(
            new InsertKeyPlan(new PropertyAssignment('external_id', 'setOrderId'), $map, 'getOrderId', true),
            InsertKeyPlanner::plan($mapper, $map, InsertKeyTarget::class, 'external_id', true),
        );
        self::assertEquals(
            new InsertKeyPlan(new PropertyAssignment('id', null), null, null, false),
            InsertKeyPlanner::plan($mapper, null, InsertKeyTarget::class, 'id', false),
        );
    }

    public function testUnknownTargetNamesTheInsertKeyThatNeedsToBeRestored(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('App\MissingOrder::number');
        InsertKeyPlanner::plan(new MapperIr('App\Orders'), null, 'App\MissingOrder', 'number', false);
    }

    public function testAccessorRollbackMustAcceptThePreviousNullKey(): void
    {
        $mapper = new MapperIr('App\Orders');
        $mapper->setAssignAccess('setter');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('setAlias cannot restore a null key');
        InsertKeyPlanner::plan($mapper, null, InsertKeyTarget::class, 'alias', false);
    }

    public function testMagicDispatchAloneCannotGuaranteeRollbackOfAnUnbackedKey(): void
    {
        $mapper = new MapperIr('App\Orders');
        $mapper->setAssignAccess('setter');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('setMissing()');
        InsertKeyPlanner::plan($mapper, null, InsertKeyTarget::class, 'missing', false);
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

    public function getAlias(): ?int
    {
        return $this->id;
    }

    public function setAlias(int $value): void
    {
        $this->id = $value;
    }

    public function __call(string $name, array $args): mixed
    {
        throw new \LogicException('Planning must never call the application');
    }
}

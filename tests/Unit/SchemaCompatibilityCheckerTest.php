<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Schema\SchemaCompatibilityChecker;
use PHPUnit\Framework\TestCase;

final class SchemaCompatibilityCheckerTest extends TestCase
{
    public function testDetectsBreakingChanges(): void
    {
        $details = [
            ['op' => 'drop_table', 'table' => 'users'],
            ['op' => 'drop_column', 'table' => 'users', 'column' => 'email'],
            ['op' => 'alter_column', 'table' => 'users', 'column' => 'age', 'field' => 'type', 'from' => 'int', 'to' => 'varchar'],
            ['op' => 'alter_column', 'table' => 'users', 'column' => 'name', 'field' => 'nullable', 'from' => true, 'to' => false],
        ];

        $result = (new SchemaCompatibilityChecker())->analyze($details);

        $this->assertCount(4, $result['breaking']);
        $this->assertSame('drop_table', $result['breaking'][0]['rule']);
        $this->assertSame('drop_column', $result['breaking'][1]['rule']);
        $this->assertSame('alter_column_type', $result['breaking'][2]['rule']);
        $this->assertSame('tighten_nullability', $result['breaking'][3]['rule']);
    }

    public function testNullableRelaxationIsWarning(): void
    {
        $details = [
            ['op' => 'alter_column', 'table' => 'users', 'column' => 'name', 'field' => 'nullable', 'from' => false, 'to' => true],
        ];

        $result = (new SchemaCompatibilityChecker())->analyze($details);

        $this->assertCount(0, $result['breaking']);
        $this->assertCount(1, $result['warnings']);
        $this->assertSame('alter_column_nullable', $result['warnings'][0]['rule']);
    }
}


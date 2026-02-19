<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Diagnostics\QueryNPlusOneDetector;
use PHPUnit\Framework\TestCase;

final class DiagnosticsNPlusOneDetectorTest extends TestCase
{
    public function testDetectsRepeatedSelectsWithDifferentBinds(): void
    {
        $detector = new QueryNPlusOneDetector(minCount: 3, minUniqueBinds: 2);

        $detector->record('select', 'SELECT * FROM users WHERE id = :id', ['id' => 1], 'default');
        $detector->record('select', 'SELECT * FROM users WHERE id = :id', ['id' => 2], 'default');
        $detector->record('select', 'SELECT * FROM users WHERE id = :id', ['id' => 3], 'default');

        $snapshot = $detector->snapshot();

        $this->assertCount(1, $snapshot['suspects']);
        $suspect = $snapshot['suspects'][0];
        $this->assertSame(3, $suspect['count']);
        $this->assertSame(3, $suspect['uniqueBinds']);
        $this->assertSame('select', $suspect['kind']);
    }

    public function testIgnoresNonSelectWhenConfigured(): void
    {
        $detector = new QueryNPlusOneDetector(minCount: 2, minUniqueBinds: 1, onlySelect: true);

        $detector->record('update', 'UPDATE users SET name = :name WHERE id = :id', ['id' => 1, 'name' => 'a'], 'default');
        $detector->record('update', 'UPDATE users SET name = :name WHERE id = :id', ['id' => 2, 'name' => 'b'], 'default');

        $snapshot = $detector->snapshot();
        $this->assertCount(0, $snapshot['suspects']);
    }
}

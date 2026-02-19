<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\IdentityMapAware;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use PHPUnit\Framework\TestCase;

final class MapperRegistryIdentityMapTest extends TestCase
{
    public function testSharedIdentityMapIsInjected(): void
    {
        $shared = new SharedIdentityMap();
        $mapper = new TestIdentityMapAwareMapper();
        $registry = new MapperRegistry(['Test' => $mapper], $shared);

        $resolved = $registry->getMapper('Test');

        $this->assertSame($mapper, $resolved);
        $this->assertSame($shared, $mapper->identityMap);
    }
}

final class TestIdentityMapAwareMapper implements IdentityMapAware
{
    public ?SharedIdentityMap $identityMap = null;

    public function setIdentityMap(SharedIdentityMap $identityMap): void
    {
        $this->identityMap = $identityMap;
    }
}

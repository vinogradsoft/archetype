<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use PHPUnit\Framework\TestCase;

final class MappingAttributeTest extends TestCase
{
    public function testMapperDefaults(): void
    {
        $attr = new Mapper(namespace: 'App\User');
        $this->assertSame('App\User', $attr->namespace);
        $this->assertSame('default', $attr->client);
        $this->assertNull($attr->xml);
    }

    public function testMapperWithAllFields(): void
    {
        $attr = new Mapper(namespace: 'App\User', client: 'replica', xml: 'user-mapper.xml');
        $this->assertSame('App\User', $attr->namespace);
        $this->assertSame('replica', $attr->client);
        $this->assertSame('user-mapper.xml', $attr->xml);
    }

    public function testSelectDefaults(): void
    {
        $attr = new Select(sql: 'SELECT 1');
        $this->assertSame('SELECT 1', $attr->sql);
        $this->assertNull($attr->resultType);
        $this->assertNull($attr->client);
    }

    public function testSelectWithAllFields(): void
    {
        $attr = new Select(sql: 'SELECT 1', resultType: 'App\User\User', client: 'replica');
        $this->assertSame('SELECT 1', $attr->sql);
        $this->assertSame('App\User\User', $attr->resultType);
        $this->assertSame('replica', $attr->client);
    }

    public function testInsertDefaults(): void
    {
        $attr = new Insert(sql: 'INSERT INTO t (a) VALUES (1)');
        $this->assertSame('INSERT INTO t (a) VALUES (1)', $attr->sql);
        $this->assertNull($attr->client);
    }

    public function testUpdateDefaults(): void
    {
        $attr = new Update(sql: 'UPDATE t SET a = 1');
        $this->assertSame('UPDATE t SET a = 1', $attr->sql);
        $this->assertNull($attr->client);
    }

    public function testDeleteDefaults(): void
    {
        $attr = new Delete(sql: 'DELETE FROM t');
        $this->assertSame('DELETE FROM t', $attr->sql);
        $this->assertNull($attr->client);
    }

    public function testResultMap(): void
    {
        $attr = new ResultMap(id: 'UserMap');
        $this->assertSame('UserMap', $attr->id);
    }
}

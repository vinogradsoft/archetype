<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSqlIdentifierValidationTest extends TestCase
{
    public function testCriteriaRejectsUnsafeColumn(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Criteria">
  <resultMap id="UserMap" type="stdClass">
    <id property="id" column="id"/>
  </resultMap>

  <criteria id="UserCriteria" resultMap="UserMap">
    <field name="id" column="id; DROP TABLE users;--" ops="eq"/>
  </criteria>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid column 'id; DROP TABLE users;--' in criteria 'UserCriteria' field 'id'");
        $parser->parseString($xml);
    }

    public function testProjectionRejectsUnsafeColumn(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Projection">
  <projection id="UserProjection">
    <field name="email" column="email) OR 1=1" />
  </projection>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid column 'email) OR 1=1' in projection 'UserProjection' field 'email'");
        $parser->parseString($xml);
    }

    public function testProjectionAggregateAllowsStar(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\ProjectionStar">
  <projection id="UserProjection">
    <count name="total" column="*"/>
  </projection>
</mapper>
XML;

        $parser = new MapperXmlParser();
        $mapper = $parser->parseString($xml);

        $projection = $mapper->getProjection('UserProjection');
        $this->assertNotNull($projection);
        $this->assertNotNull($projection->getAggregate('total'));
    }

    public function testPaginationRejectsUnsafeColumn(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Pagination">
  <pagination id="UserKeyset" mode="keyset">
    <field name="id" column="id DESC" dir="asc"/>
  </pagination>
</mapper>
XML;

        $parser = new MapperXmlParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid column 'id DESC' in pagination 'UserKeyset' field 'id'");
        $parser->parseString($xml);
    }
}


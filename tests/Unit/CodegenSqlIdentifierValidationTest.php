<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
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

        $parser = new MappingCompiler();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid column 'id; DROP TABLE users;--' in criteria 'UserCriteria' field 'id'");
        $parser->validateXml($xml);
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

        $parser = new MappingCompiler();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid column 'email) OR 1=1' in projection 'UserProjection' field 'email'");
        $parser->validateXml($xml);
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

        $parser = new MappingCompiler();
        $mapper = $parser->validateXml($xml);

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

        $parser = new MappingCompiler();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid column 'id DESC' in pagination 'UserKeyset' field 'id'");
        $parser->validateXml($xml);
    }
}


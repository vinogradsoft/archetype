<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTopLevelSetOperatorPolicyGuardTest extends TestCase
{
    public function testTopLevelUnionWithGlobalFilterIsRejectedAtParseTime(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpGlobal" globalFilter="tenant_id = #{tenantId}">
  <select id="find" resultType="array">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Top-level UNION/INTERSECT/EXCEPT is not supported');

        $parser->parseString($xml);
    }

    public function testTopLevelUnionWithPolicyScopeParamIsRejectedAtParseTime(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpPolicy">
  <select id="find" resultType="array" policyScopeParam="scope">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Top-level UNION/INTERSECT/EXCEPT is not supported');

        $parser->parseString($xml);
    }

    public function testTopLevelUnionWithSoftDeleteIsRejectedAtParseTime(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpSoftDelete" softDeleteColumn="deleted_at">
  <select id="find" resultType="array">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Top-level UNION/INTERSECT/EXCEPT is not supported');

        $parser->parseString($xml);
    }

    public function testTopLevelUnionWithTenantScopeIsRejectedAtParseTime(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpTenant" tenantColumn="tenant_id" tenantParam="tenantId">
  <select id="find" resultType="array">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Top-level UNION/INTERSECT/EXCEPT is not supported');

        $parser->parseString($xml);
    }

    public function testTopLevelUnionWithoutAppendedPoliciesRemainsAllowed(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpAllowed">
  <select id="find" resultType="array">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $mapper = $parser->parseString($xml);

        $this->assertNotNull($mapper->getStatement('find'));
    }

    public function testTopLevelUnionWithMapperGlobalFilterButApplyGlobalFilterFalseRemainsAllowed(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\SetOpGlobalDisabled" globalFilter="tenant_id = #{tenantId}">
  <select id="find" resultType="array" applyGlobalFilter="false">
    SELECT id FROM a
    UNION ALL
    SELECT id FROM b
  </select>
</mapper>
XML;

        $mapper = $parser->parseString($xml);

        $this->assertNotNull($mapper->getStatement('find'));
    }
}

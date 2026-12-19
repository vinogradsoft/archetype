<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenTextSubstitutionDisabledTest extends TestCase
{
    public function testTextSubstitutionIsDisabledByDefault(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleTextSubDisabled">
  <select id="selectUsers" resultType="array">
    SELECT * FROM users ORDER BY ${orderBy}
  </select>
</mapper>
XML;

        $parser = new MappingCompiler();

        $this->expectException(MappingException::class);
        $parser->validateXml($xml);
    }
}

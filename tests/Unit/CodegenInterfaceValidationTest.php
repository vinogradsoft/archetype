<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenInterfaceValidationTest extends TestCase
{
    public function testInvalidInterfaceAttributeFailsFast(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Iface" interface="Bad/Interface">
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid interface');

        $parser->parseString($xml);
    }
}


<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenAggregateOrderTest extends TestCase
{
    public function testAggregateOrderForCrossDbExample(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/examples/cross-db-http.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new AggregateOrderGenerator();
        $order = $generator->generate([$mapper]);

        $user = 'Archetype\\Examples\\CrossDbHttp\\User';
        $invoice = 'Archetype\\Examples\\CrossDbHttp\\Invoice';
        $profile = 'Archetype\\Examples\\CrossDbHttp\\Profile';

        $this->assertArrayHasKey($user, $order);
        $this->assertArrayHasKey($invoice, $order);
        $this->assertArrayHasKey($profile, $order);
        $this->assertGreaterThan($order[$invoice], $order[$user]);
        $this->assertGreaterThan($order[$profile], $order[$user]);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

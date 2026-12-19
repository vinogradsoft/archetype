<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\Generator\Planner\AggregateOrderPlan;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenAggregateOrderTest extends TestCase
{
    public function testAggregateOrderForCrossDbExample(): void
    {
        $path = $this->rootPath('tests/fixtures/xml/examples/cross-db-http.xml');

        $this->assertFileExists($path);
        $mapping = (new MappingCompiler())->compileFile($path);
        $plan = new AggregateOrderPlan([$mapping]);
        $order = $plan->priorities;

        $user = 'Archetype\\Examples\\CrossDbHttp\\User';
        $invoice = 'Archetype\\Examples\\CrossDbHttp\\Invoice';
        $profile = 'Archetype\\Examples\\CrossDbHttp\\Profile';

        $this->assertArrayHasKey($user, $order);
        $this->assertArrayHasKey($invoice, $order);
        $this->assertArrayHasKey($profile, $order);
        $this->assertGreaterThan($order[$invoice], $order[$user]);
        $this->assertGreaterThan($order[$profile], $order[$user]);

        $writer = new class extends PhpClassWriter {
            protected function header(string $namespace, string $name): string
            {
                return parent::header($namespace, $name) . "\n// {$namespace}\\{$name}";
            }
        };
        $generator = new AggregateOrderGenerator(new GeneratorContext(), $writer);
        $files = $generator->render($plan);
        self::assertCount(1, $files);
        $source = reset($files);
        self::assertStringContainsString("// {$plan->className}\n", $source);
        self::assertStringEndsWith("\n}\n", $source);
        token_get_all($source, TOKEN_PARSE);
        self::assertSame([], $generator->render(new AggregateOrderPlan([])));
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

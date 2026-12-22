<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\AggregateOrderPlan;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenAggregateOrderTest extends TestCase
{
    public static function relationTargets(): iterable
    {
        yield 'joined' => ['resultMap="B"', null, 'B', 'B'];
        yield 'select' => ['select="load" column="id"', null, 'C', null];
        yield 'profile' => ['select="load" column="id"', 'pg', 'D', null];
        yield 'fallback' => ['select="load" column="id"', 'other', 'C', null];
        yield 'explicit beats select' => ['resultMap="B" select="load" column="id"', 'pg', 'B', null];
        yield 'unknown explicit never falls back' => ['resultMap="X" select="load" column="id"', 'pg', null, null];
    }

    /** @dataProvider relationTargets */
    public function testOwnedAndReferencedAggregatesUseTheSelectedTarget(
        string $source, ?string $profile, ?string $target, ?string $joined,
    ): void {
        foreach (['owned', 'reference'] as $ownership) {
            $mapper = (new MapperXmlParser())->parseDraft(<<<XML
                <mapper namespace="App\Orders">
                  <resultMap id="A" type="App\A">
                    <id property="id" column="id"/>
                    <collection property="items" ownership="{$ownership}" {$source}/>
                  </resultMap>
                  <resultMap id="B" type="App\B"><id property="id" column="bid"/></resultMap>
                  <resultMap id="C" type="App\C"><id property="id" column="cid"/></resultMap>
                  <resultMap id="D" type="App\D"><id property="id" column="did"/></resultMap>
                  <select id="load" resultMap="C">SELECT cid FROM c WHERE id = #{id}</select>
                  <select id="load" resultMap="D" profile="pg">SELECT did FROM d WHERE id = #{id}</select>
                </mapper>
                XML, profile: $profile)->mapper;
            $relation = $mapper->getResultMap('A')->getCollections()[0];
            self::assertSame($joined, $relation->getJoinedResultMapId());
            self::assertSame($target, $mapper->relationTarget($relation)?->getId());
            $order = (new AggregateOrderPlan([$mapper]))->priorities;
            $expected = ['App\A', 'App\B', 'App\C', 'App\D'];
            if ($target !== null) {
                $index = array_search('App\\' . $target, $expected, true);
                if ($ownership === 'owned') {
                    array_splice($expected, $index, 1);
                } else {
                    array_shift($expected);
                    array_splice($expected, $index, 0, ['App\A']);
                }
            }
            self::assertSame($expected, array_keys($order), $ownership);
        }
    }

    public function testAggregateOrderForCrossDbExample(): void
    {
        $path = ProjectRoot::path('tests/fixtures/xml/examples/cross-db-http.xml');

        $this->assertFileExists($path);
        $mapping = (new MappingCompiler())->compileFile($path);
        $plan = new AggregateOrderPlan([$mapping->mapper]);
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
        $generator = new AggregateOrderGenerator($writer);
        $files = $generator->render($plan);
        self::assertCount(1, $files);
        $source = reset($files);
        self::assertStringContainsString("// {$plan->className}\n", $source);
        self::assertStringEndsWith("\n}\n", $source);
        token_get_all($source, TOKEN_PARSE);
        self::assertSame([], $generator->render(new AggregateOrderPlan([])));
    }
}

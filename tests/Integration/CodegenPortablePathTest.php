<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\Company\Console\ConsoleRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenPortablePathTest extends TestCase
{
    public static function reservedComponents(): iterable
    {
        $names = ['CON', 'PRN', 'AUX', 'NUL', 'CONIN$', 'CONOUT$'];
        foreach (['COM', 'LPT'] as $prefix) {
            foreach ([...range(1, 9), '¹', '²', '³'] as $digit) {
                $names[] = $prefix . $digit;
            }
        }
        foreach ($names as $name) {
            $mixed = ucfirst(strtolower($name));
            yield "$name directory" => ["Plugin\\./$mixed//Items.php", $mixed];
            yield "$name file" => ["Plugin/$name.inc.PHP", "$name.inc.PHP"];
        }
        yield 'bare device file' => ['Plugin/nul', 'nul'];
        yield 'control character' => ["Addon/Bad\x1FName.php", "Bad\x1FName.php"];
        yield 'single-byte superscript' => ["Addon/Com\xB2/read.php", "Com\xB2"];
        foreach (['Nul .php', 'bad.', 'bad ', 'a:b', 'a*b', 'a?b', 'a"b', 'a<b', 'a>b', 'a|b'] as $part) {
            yield $part => ["Plugin/$part/Data.php", $part];
        }
    }

    /** @dataProvider reservedComponents */
    public function testExtensionsCannotPartiallyClaimAGroupWithAnInvalidComponent(string $path, string $part): void
    {
        $output = new GeneratedFiles();
        $output->add('first', ['Ready.php' => 'first']);
        try {
            $output->add('custom writer', ['Other.php' => 'other', $path => 'invalid']);
            self::fail('Invalid path was accepted');
        } catch (MappingException $error) {
            self::assertStringContainsString('custom writer', $error->getMessage());
            self::assertStringContainsString("'$part'", $error->getMessage());
        }
        self::assertSame(['Ready.php' => 'first'], $output->all());
        $output->add('retry', ['Other.php' => 'ok']);
        self::assertSame('ok', $output->all()['Other.php']);
    }

    public static function invalidClasses(): iterable
    {
        yield 'namespace' => ['Company\Prn\Reports', '', 'Prn'];
        yield 'leaf' => ['Company\Reports', '<pagination id="CoM1"/>', 'CoM1.php'];
        yield 'PSR-0 directory' => ['Company\Reports', '<pagination id="Page__Lpt9_Items"/>', 'Lpt9'];
        yield 'PSR-0 leaf' => ['Company\Reports', '<projection id="Rows_con"><field name="id" column="id"/></projection>', 'con.php'];
        yield 'class prefix' => ['Company\Reports', '', 'Aux', 'Aux_Reading'];
    }

    /** @dataProvider invalidClasses */
    public function testCompilerChecksFinalPsrZeroDestinations(
        string $namespace,
        string $definition,
        string $component,
        string $prefix = 'Reports',
    ): void {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'$component'");
        (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="$namespace" classPrefix="$prefix">$definition</mapper>
            XML);
    }

    public function testExternalTypesFieldsSqlAndSimilarNamesRemainAvailable(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\Company\Console">
                <resultMap id="Entry" type="Vendor\NUL\External_LPT1">
                    <id property="aux" column="con"/>
                </resultMap>
                <pagination id="Com10_Page"/>
                <select id="prn" resultType="array">SELECT #{aux} AS con</select>
            </mapper>
            XML);
        $output = (new StubGenerator())->generate($mapping);
        $output->checkMappedTypes(['company.xml' => $mapping->mapper]);
        self::assertArrayHasKey('Test/Generated/Company/Console/Com10/Page.php', $output->all());
        GeneratedClasses::load($output);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = ConsoleRegistry::create($clients, new SessionContext());
        self::assertSame([['con' => 7]], $mapper->prn(7));
    }
}

<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Allowlist\ExampleAllowlist\User;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class CodegenUpdateFieldsAllowlistTest extends TestCase
{
    private const string MASKED_UPDATE = <<<'XML'
        <mapper namespace="Test\Integration\Generated\OnlyName"
                interface="Archetype\Codegen\Allowlist\ExampleAllowlist\Repository">
          <resultMap id="UserMap" type="Archetype\Codegen\Allowlist\ExampleAllowlist\User" update="updateUser">
            <id property="id" column="id"/>
            <result property="name" column="name"/>
            <result property="status" column="status"/>
          </resultMap>
          <update id="updateUser">
            UPDATE users
            <set><if test="fields.name">name = #{user.name}</if></set>
            <where>id = #{user.id}</where>
          </update>
        </mapper>
        XML;

    public function testReadOnlyFieldsStayOutOfTheWriteMask(): void
    {
        $ir = (new MapperXmlParser())->parseString(self::MASKED_UPDATE);
        foreach ((new StubGenerator())->write($ir, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')
            ->with('UPDATE users SET name = :user__name WHERE id = :user__id', ['user__name' => 'New', 'user__id' => 1])
            ->willReturn(['rowCount' => 1]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = Generated\OnlyName\OnlyNameRegistry::create($clients);
        $user = new User();
        $user->id = 1;
        $user->name = 'New';
        $user->status = 'local';
        self::assertSame(['name' => true], $mapper->updateFieldsAllowlist($user));
        self::assertSame([], $mapper->updateGraph($user, []));
        self::assertSame([], $mapper->updateGraph($user, ['status' => true]));
        self::assertSame(['name' => true], $mapper->updateGraph($user, ['name' => true, 'status' => true]));
    }

    public function testUnreachableAssignmentsFailAtGeneration(): void
    {
        $ir = (new MapperXmlParser())->parseString(str_replace(
            '</set>',
            '<if test="fields.sttaus">, status = #{user.status}</if></set>',
            self::MASKED_UPDATE
        ));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown SET key 'fields.sttaus' for update 'updateUser' in resultMap 'UserMap'");
        (new StubGenerator())->generate($ir);
    }

    public function testMissingOptimisticVersionFailsAtGeneration(): void
    {
        $ir = (new MapperXmlParser())->parseString(str_replace(
            '<update id="updateUser">',
            '<update id="updateUser" optimisticLock="true" versionProperty="status">',
            self::MASKED_UPDATE
        ));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Missing SET key 'fields.status' for optimistic update 'updateUser'");
        (new StubGenerator())->generate($ir);
    }

    public function testAConditionalGuardCannotSilentlySkipARequestedGraphField(): void
    {
        $ir = (new MapperXmlParser())->parseString(str_replace(
            'fields.name',
            'fields.name and user.id == 2',
            self::MASKED_UPDATE
        ));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cannot determine written fields for update 'updateUser' in resultMap 'UserMap'");
        (new StubGenerator())->generate($ir);
    }

    public function testAllowlistUsesWriteMapUpdateFields(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-update-allowlist.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Allowlist/ExampleAllowlist/ExampleAllowlistMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $code = $files[$mapperPath];

        $block = $this->extractMethodBlock($code, 'updateUserFieldsAllowlist');
        $this->assertStringContainsString("'name' => true", $block);
        $this->assertStringContainsString("'email' => true", $block);
        $this->assertStringNotContainsString('status', $block);
        $this->assertStringNotContainsString("'id' => true", $block);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

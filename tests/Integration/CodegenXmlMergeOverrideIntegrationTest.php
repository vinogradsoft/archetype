<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

final class CodegenXmlMergeOverrideIntegrationTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testMultiFileOverrideAffectsGeneratedDataAccessSql(): void
    {
        $base = $this->writeXml(
            '10-vendor.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <resultMap id="UserMap" type="Archetype\Codegen\User\ExampleUser\User">
    <id property="id" column="id"/>
    <result property="username" column="username"/>
    <result property="uuid" column="uuid"/>
  </resultMap>

  <select id="getUser" resultMap="UserMap">
    SELECT id, username, uuid
    FROM users
    WHERE id = #{id}
  </select>

  <insert id="insertUser">
    INSERT INTO users (username, uuid)
    VALUES (#{username}, #{uuid})
  </insert>

  <update id="renameUser">
    UPDATE users
    SET username = #{username}
    WHERE id = #{id}
  </update>

  <delete id="deleteUser">
    DELETE FROM users
    WHERE id = #{id}
  </delete>
</mapper>
XML
        );
        $override = $this->writeXml(
            '20-app.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <select id="getUser" resultMap="UserMap">
    SELECT id, username, uuid
    FROM users
    WHERE id = #{id} AND active = 1
  </select>
</mapper>
XML
        );

        $merge = (new XmlMergeService())->mergeFiles([$base, $override]);
        $mergedXml = $merge->mergedXml['Archetype\\Codegen\\User\\ExampleUser'] ?? null;
        $this->assertNotNull($mergedXml);

        $mergedPath = $this->writeRaw('merged.xml', (string)$mergedXml);

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $mapper = $parser->parseFile($mergedPath);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('active = 1', $dataAccessCode);
    }

    private function writeXml(string $name, string $contents): string
    {
        return $this->writeRaw($name, $contents);
    }

    private function writeRaw(string $name, string $contents): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-merge-integration-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $contents);
        return $path;
    }

    private function deleteDir(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }
}


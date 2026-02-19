<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class CodegenToolXmlMergeTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testCodegenUsesMergedOverrideForSameMapper(): void
    {
        $inDir = $this->mkdirPath('in');
        $outDir = $this->mkdirPath('out');

        $base = <<<'XML'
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
XML;
        $override = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <select id="getUser" resultMap="UserMap">
    SELECT id, username, uuid
    FROM users
    WHERE id = #{id} AND active = 1
  </select>
</mapper>
XML;

        file_put_contents($inDir . '/base.xml', $base);
        file_put_contents($inDir . '/override.xml', $override);

        $tool = new CodegenTool(dirname(__DIR__, 2));
        $result = $tool->execute(new CodegenOptions(
            inPath: $inDir,
            outDir: $outDir,
            list: true,
            dryRun: false
        ));

        self::assertGreaterThan(0, $result->totalFiles);
        $dataAccessPath = $outDir . '/Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        self::assertFileExists($dataAccessPath);
        $code = (string)file_get_contents($dataAccessPath);
        self::assertStringContainsString('active = 1', $code);
    }

    public function testCodegenFailsWhenXmlMergeTypeConflictDetected(): void
    {
        $inDir = $this->mkdirPath('in-conflict');
        $outDir = $this->mkdirPath('out-conflict');

        $base = <<<'XML'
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
XML;
        $override = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <update id="getUser">
    UPDATE users
    SET username = #{username}
    WHERE id = #{id}
  </update>
</mapper>
XML;

        file_put_contents($inDir . '/base.xml', $base);
        file_put_contents($inDir . '/override.xml', $override);

        $tool = new CodegenTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new CodegenOptions(
                inPath: $inDir,
                outDir: $outDir,
                list: true,
                dryRun: false
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            self::assertStringContainsString('XML merge conflict:', $e->getMessage());
            self::assertStringContainsString('Archetype\\Codegen\\User\\ExampleUser|statement|getUser', $e->getMessage());
            self::assertStringContainsString($inDir . '/base.xml', $e->getMessage());
            self::assertStringContainsString($inDir . '/override.xml', $e->getMessage());
        }
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-codegen-merge-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . '/' . $name;
        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }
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


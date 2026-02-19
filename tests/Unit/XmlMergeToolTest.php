<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use PHPUnit\Framework\TestCase;

final class XmlMergeToolTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testMergeWritesOutputAndJsonReport(): void
    {
        $inDir = $this->mkdirPath('in');
        $outDir = $this->mkdirPath('out');
        $report = $this->mkdirPath('artifacts') . '/xml-merge-report.json';

        file_put_contents($inDir . '/base.xml', $this->baseXml());
        file_put_contents($inDir . '/override.xml', $this->overrideXml());

        $tool = new XmlMergeTool(dirname(__DIR__, 2));
        $result = $tool->execute(new XmlMergeOptions(
            inPath: $inDir,
            outDir: $outDir,
            reportOut: $report,
            pretty: true,
            strict: false
        ));

        self::assertFalse($result->hasConflicts());
        self::assertSame(1, count($result->mapperKeys));
        self::assertSame(1, count($result->writtenFiles));
        self::assertFileExists($result->writtenFiles[0]);
        self::assertStringContainsString('active = 1', (string)file_get_contents($result->writtenFiles[0]));
        self::assertFileExists($report);
        $decoded = json_decode((string)file_get_contents($report), true);
        self::assertIsArray($decoded);
        self::assertSame('ok', $decoded['status'] ?? null);
        self::assertSame(1, $decoded['merged']['count'] ?? null);
        self::assertSame([], $decoded['conflicts'] ?? null);
    }

    public function testStrictModeFailsOnConflictAndStillWritesReport(): void
    {
        $inDir = $this->mkdirPath('in-conflict');
        $outDir = $this->mkdirPath('out-conflict');
        $report = $this->mkdirPath('artifacts-conflict') . '/xml-merge-report.json';

        file_put_contents($inDir . '/base.xml', $this->baseXml());
        file_put_contents($inDir . '/override.xml', $this->conflictXml());

        $tool = new XmlMergeTool(dirname(__DIR__, 2));

        try {
            $tool->execute(new XmlMergeOptions(
                inPath: $inDir,
                outDir: $outDir,
                reportOut: $report,
                pretty: true,
                strict: true
            ));
            $this->fail('Expected ToolException was not thrown');
        } catch (ToolException $e) {
            self::assertStringContainsString('XML merge conflict:', $e->getMessage());
            self::assertFileExists($report);
            $decoded = json_decode((string)file_get_contents($report), true);
            self::assertIsArray($decoded);
            self::assertSame('conflict', $decoded['status'] ?? null);
            self::assertNotEmpty($decoded['conflicts'] ?? []);
        }
    }

    private function baseXml(): string
    {
        return <<<'XML'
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
</mapper>
XML;
    }

    private function overrideXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <select id="getUser" resultMap="UserMap">
    SELECT id, username, uuid
    FROM users
    WHERE id = #{id} AND active = 1
  </select>
</mapper>
XML;
    }

    private function conflictXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="Archetype\Codegen\User\ExampleUser" interface="Archetype\Codegen\User\ExampleUser\UserRepository">
  <update id="getUser">
    UPDATE users
    SET username = #{username}
    WHERE id = #{id}
  </update>
</mapper>
XML;
    }

    private function mkdirPath(string $name): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-xml-merge-tool-' . bin2hex(random_bytes(6));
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


<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ArchetypeApplication;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class XmlMergeCommandTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testJsonOutputContainsMergedSummary(): void
    {
        $inDir = $this->mkdirPath('in');
        file_put_contents($inDir . '/base.xml', $this->baseXml());
        file_put_contents($inDir . '/override.xml', $this->overrideXml());

        $app = new ArchetypeApplication();
        $command = $app->find('xml:merge');
        $tester = new CommandTester($command);

        $exit = $tester->execute([
            '--in' => $inDir,
            '--json' => true,
            '--pretty' => true,
        ]);

        self::assertSame(0, $exit);
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertSame('ok', $decoded['status'] ?? null);
        self::assertSame(1, $decoded['merged']['count'] ?? null);
        self::assertSame([], $decoded['conflicts'] ?? null);
    }

    public function testStrictModeReturnsErrorJsonOnConflict(): void
    {
        $inDir = $this->mkdirPath('in-conflict');
        file_put_contents($inDir . '/base.xml', $this->baseXml());
        file_put_contents($inDir . '/override.xml', $this->conflictXml());

        $app = new ArchetypeApplication();
        $command = $app->find('xml:merge');
        $tester = new CommandTester($command);

        $exit = $tester->execute([
            '--in' => $inDir,
            '--strict' => true,
            '--json' => true,
            '--pretty' => true,
        ]);

        self::assertSame(2, $exit);
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertFalse((bool)($decoded['ok'] ?? true));
        self::assertStringContainsString('XML merge conflict:', (string)($decoded['error']['message'] ?? ''));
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
            $this->tmpDir = sys_get_temp_dir() . '/archetype-xml-merge-command-' . bin2hex(random_bytes(6));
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


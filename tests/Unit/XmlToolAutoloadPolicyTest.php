<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlToolAutoloadPolicyTest extends TestCase
{
    public function testCodegenRejectsExternalAutoloadWhenPolicyRepo(): void
    {
        [$base, $repoRoot, $inDir, $outDir, $marker, $symlinkAutoload] = $this->prepareFixture();

        try {
            $tool = new CodegenTool($repoRoot);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage("Autoload file escapes repository root under policy 'repo'");
            $tool->execute(new CodegenOptions(
                inputPaths: [$inDir],
                outDir: $outDir,
                autoloadPath: $symlinkAutoload,
                autoloadPolicy: 'repo',
                dryRun: true
            ));
        } finally {
            self::assertFileDoesNotExist($marker);
            $this->rmrf($base);
        }
    }

    public function testDiagnosticsRejectsExternalAutoloadWhenPolicyRepo(): void
    {
        [$base, $repoRoot, $inDir, , $marker, $symlinkAutoload] = $this->prepareFixture();

        try {
            $tool = new DiagnosticsTool($repoRoot);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage("Autoload file escapes repository root under policy 'repo'");
            $tool->execute(new DiagnosticsOptions(
                inputPaths: [$inDir],
                autoloadPath: $symlinkAutoload,
                autoloadPolicy: 'repo',
                noSql: true
            ));
        } finally {
            self::assertFileDoesNotExist($marker);
            $this->rmrf($base);
        }
    }

    public function testCodegenAllowsExternalAutoloadWhenPolicyAny(): void
    {
        [$base, $repoRoot, $inDir, $outDir, $marker, $symlinkAutoload] = $this->prepareFixture();

        try {
            $tool = new CodegenTool($repoRoot);
            $result = $tool->execute(new CodegenOptions(
                inputPaths: [$inDir],
                outDir: $outDir,
                autoloadPath: $symlinkAutoload,
                autoloadPolicy: 'any',
                dryRun: true
            ));

            self::assertGreaterThan(0, $result->totalFiles);
            self::assertFileExists($marker);
            self::assertStringContainsString('loaded', (string)file_get_contents($marker));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testCodegenRejectsUnknownAutoloadPolicy(): void
    {
        [$base, $repoRoot, $inDir, $outDir] = $this->prepareFixture();

        try {
            $tool = new CodegenTool($repoRoot);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('Invalid --autoload-policy, expected repo|any');
            $tool->execute(new CodegenOptions(
                inputPaths: [$inDir],
                outDir: $outDir,
                autoloadPolicy: 'invalid-policy',
                dryRun: true
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDiagnosticsAllowsExternalAutoloadWhenPolicyAny(): void
    {
        [$base, $repoRoot, $inDir, , $marker, $symlinkAutoload] = $this->prepareFixture();

        try {
            $tool = new DiagnosticsTool($repoRoot);
            $result = $tool->execute(new DiagnosticsOptions(
                inputPaths: [$inDir],
                autoloadPath: $symlinkAutoload,
                autoloadPolicy: 'any',
                noSql: true
            ));

            self::assertSame(1, $result->parsedCount);
            self::assertFileExists($marker);
            self::assertStringContainsString('loaded', (string)file_get_contents($marker));
        } finally {
            $this->rmrf($base);
        }
    }

    public function testDiagnosticsRejectsUnknownAutoloadPolicy(): void
    {
        [$base, $repoRoot, $inDir] = $this->prepareFixture();

        try {
            $tool = new DiagnosticsTool($repoRoot);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('Invalid --autoload-policy, expected repo|any');
            $tool->execute(new DiagnosticsOptions(
                inputPaths: [$inDir],
                autoloadPolicy: 'invalid-policy',
                noSql: true
            ));
        } finally {
            $this->rmrf($base);
        }
    }

    /**
     * @return array{0:string,1:string,2:string,3:string,4:string,5:string}
     */
    private function prepareFixture(): array
    {
        $base = sys_get_temp_dir() . '/archetype-autoload-policy-' . bin2hex(random_bytes(6));
        $repoRoot = $base . '/repo';
        $inDir = $repoRoot . '/in';
        $outDir = $repoRoot . '/out';
        $autoloadDir = $repoRoot . '/autoload';
        $outsideDir = $base . '/outside';
        $outsideAutoload = $outsideDir . '/autoload.php';
        $symlinkAutoload = $autoloadDir . '/escape.php';
        $marker = $base . '/marker.log';

        mkdir($inDir, 0775, true);
        mkdir($outDir, 0775, true);
        mkdir($autoloadDir, 0775, true);
        mkdir($outsideDir, 0775, true);

        file_put_contents($inDir . '/mapper.xml', $this->sampleXml());
        $autoloadPhp = "<?php\nfile_put_contents(" . var_export($marker, true) . ", \"loaded\\n\", FILE_APPEND);\n";
        file_put_contents($outsideAutoload, $autoloadPhp);
        symlink($outsideAutoload, $symlinkAutoload);

        return [$base, $repoRoot, $inDir, $outDir, $marker, $symlinkAutoload];
    }

    private function sampleXml(): string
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
    }

    private function rmrf(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->rmrf($path . DIRECTORY_SEPARATOR . $item);
        }
        @rmdir($path);
    }
}

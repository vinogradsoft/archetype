<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\HookSecurityPolicy;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HookSecurityPolicyTest extends TestCase
{
    public function testNormalizeHookAllowedRootsRejectsPathOutsideRepoRoot(): void
    {
        $policy = new HookSecurityPolicy(dirname(__DIR__, 2));

        $outsideRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hook-allow-root-' . uniqid('', true);
        if (!@mkdir($outsideRoot, 0775, true) && !is_dir($outsideRoot)) {
            self::fail('Failed to create temp directory');
        }

        try {
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('outside repoRoot');

            $policy->normalizeHookAllowedRoots([$outsideRoot], 'repo');
        } finally {
            @rmdir($outsideRoot);
        }
    }

    public function testBuildSchemaHookEnvSetsDeterministicPathAndMetadataForRepoStrict(): void
    {
        $policy = new HookSecurityPolicy(dirname(__DIR__, 2));
        $payload = [
            'action' => 'apply',
            'direction' => 'up',
            'mode' => 'dry-run',
            'migrationId' => 'abc123',
            'statementsTotal' => 7,
            'manualCount' => 2,
            'applied' => true,
            'skipped' => false,
            'failedStatements' => 1,
        ];

        $env = $policy->buildSchemaHookEnv('pre', $payload, ['PATH'], 'repo-strict');

        self::assertSame('pre', $env['ARCHETYPE_SCHEMA_HOOK_STAGE'] ?? null);
        self::assertSame('apply', $env['ARCHETYPE_SCHEMA_HOOK_ACTION'] ?? null);
        self::assertSame('up', $env['ARCHETYPE_SCHEMA_HOOK_DIRECTION'] ?? null);
        self::assertSame('dry-run', $env['ARCHETYPE_SCHEMA_HOOK_MODE'] ?? null);
        self::assertSame('abc123', $env['ARCHETYPE_SCHEMA_HOOK_MIGRATION_ID'] ?? null);
        self::assertSame('7', $env['ARCHETYPE_SCHEMA_HOOK_STATEMENTS_TOTAL'] ?? null);
        self::assertSame('2', $env['ARCHETYPE_SCHEMA_HOOK_MANUAL_COUNT'] ?? null);
        self::assertSame('1', $env['ARCHETYPE_SCHEMA_HOOK_APPLIED'] ?? null);
        self::assertSame('0', $env['ARCHETYPE_SCHEMA_HOOK_SKIPPED'] ?? null);
        self::assertSame('1', $env['ARCHETYPE_SCHEMA_HOOK_FAILED_STATEMENTS'] ?? null);
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::assertSame('/usr/local/bin:/usr/bin:/bin', $env['PATH'] ?? null);
        }
    }

    public function testNormalizeHookScriptsResolvesRelativePathsAgainstRepoRoot(): void
    {
        $repoRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hook-policy-repo-' . uniqid('', true);
        $hooksDir = $repoRoot . DIRECTORY_SEPARATOR . 'hooks';
        $scriptPath = $hooksDir . DIRECTORY_SEPARATOR . 'pre.sh';

        if (!@mkdir($hooksDir, 0775, true) && !is_dir($hooksDir)) {
            self::fail('Failed to create hooks directory');
        }

        try {
            if (@file_put_contents($scriptPath, "#!/bin/sh\nexit 0\n") === false) {
                self::fail('Failed to create hook script');
            }
            @chmod($scriptPath, 0775);

            $policy = new HookSecurityPolicy($repoRoot);
            $scripts = $policy->normalizeHookScripts(['hooks/pre.sh'], 'pre', 'any', []);

            self::assertSame([realpath($scriptPath)], $scripts);
        } finally {
            @unlink($scriptPath);
            @rmdir($hooksDir);
            @rmdir($repoRoot);
        }
    }

    /**
     * @group security
     * @dataProvider interpreterAliases
     */
    public function testStrictHooksRejectProjectAliasesForSystemInterpreters(string $target, string $args): void
    {
        $root = sys_get_temp_dir() . '/hook-interpreter-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0700));
        $alias = $root . '/' . basename($target);
        $hook = $root . '/pre.sh';

        try {
            self::assertTrue(symlink($target, $alias));
            self::assertNotFalse(file_put_contents($hook, "#!{$alias}{$args}\nexit 0\n"));
            self::assertTrue(chmod($hook, 0700));

            $policy = new HookSecurityPolicy($root);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('interpreter is not allowed');
            $policy->normalizeHookScripts([$hook], 'pre', 'repo-strict', []);
        } finally {
            @unlink($hook);
            @unlink($alias);
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function interpreterAliases(): iterable
    {
        yield 'env launcher' => ['/usr/bin/env', ' sh'];
        yield 'direct shell' => ['/bin/sh', ''];
    }

    public function testSignatureAndRevalidationRequireLocalFileNames(): void
    {
        $policy = new HookSecurityPolicy(__DIR__);
        foreach (['file://' . __FILE__, __FILE__ . "\0"] as $file) {
            foreach ([
                fn() => $policy->readHookScriptSignature($file, 'validation'),
                fn() => $policy->revalidateHookScriptBeforeExecution($file, 'pre', 'any', []),
            ] as $check) {
                try {
                    $check();
                    self::fail('Expected a local hook script');
                } catch (ToolException $error) {
                    self::assertSame(ToolException::EXIT_HOOK, $error->exitCode());
                    self::assertStringContainsString('local hook script', $error->getMessage());
                }
            }
        }
    }

    public function testReadHookScriptSignatureReturnsDevInoHash(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hook_sig_');
        self::assertNotFalse($file);
        file_put_contents($file, "#!/bin/sh\nexit 0\n");
        chmod($file, 0755);

        try {
            $policy = new HookSecurityPolicy(sys_get_temp_dir());
            $sig = $policy->readHookScriptSignature($file, 'test');

            self::assertArrayHasKey('dev', $sig);
            self::assertArrayHasKey('ino', $sig);
            self::assertArrayHasKey('hash', $sig);
            self::assertIsInt($sig['dev']);
            self::assertIsInt($sig['ino']);
            self::assertSame(64, strlen($sig['hash']), 'SHA-256 hash should be 64 hex chars');
        } finally {
            @unlink($file);
        }
    }

    public function testRevalidationDetectsContentChange(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hook_reval_');
        self::assertNotFalse($file);
        file_put_contents($file, "#!/bin/sh\nexit 0\n");
        chmod($file, 0755);

        try {
            $policy = new HookSecurityPolicy(sys_get_temp_dir());
            $sig = $policy->readHookScriptSignature($file, 'validation');

            // Mutate content (same inode, same permissions).
            file_put_contents($file, "#!/bin/sh\necho MUTATED\nexit 0\n");

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('content changed after validation');

            $real = realpath($file);
            $policy->revalidateHookScriptBeforeExecution(
                script: $real,
                stage: 'post',
                hookPolicy: 'any',
                hookAllowedRoots: [],
                expectedSignature: $sig,
            );
        } finally {
            @unlink($file);
        }
    }

    public function testRevalidationPassesForUnchangedFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hook_reval_ok_');
        self::assertNotFalse($file);
        file_put_contents($file, "#!/bin/sh\nexit 0\n");
        chmod($file, 0755);

        try {
            $policy = new HookSecurityPolicy(sys_get_temp_dir());
            $sig = $policy->readHookScriptSignature($file, 'validation');

            $real = realpath($file);
            $result = $policy->revalidateHookScriptBeforeExecution(
                script: $real,
                stage: 'post',
                hookPolicy: 'any',
                hookAllowedRoots: [],
                expectedSignature: $sig,
            );

            self::assertSame($real, $result);
        } finally {
            @unlink($file);
        }
    }
}

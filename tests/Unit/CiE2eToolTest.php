<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\CiE2eOptions;
use Archetype\Tool\CiE2eTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class CiE2eToolTest extends TestCase
{
    public function testBuildPlanSkipsWithoutDbEnv(): void
    {
        $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
        $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_SOCKET', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_DB', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_USER', null);

        $tool = new CiE2eTool(dirname(__DIR__, 2));
        $plan = $tool->buildPlan(new CiE2eOptions());

        self::assertTrue($plan->skip);
        self::assertSame('missing DB env for matrix (requires both PG and MySQL)', $plan->skipReason);
        self::assertNull($plan->commands);
    }

    public function testBuildPlanReturnsCommandsWhenBothDbsPresent(): void
    {
        $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
        $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
        $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');
        $this->setEnv('ARCHETYPE_TEST_MYSQL_HOST', 'mysql');
        $this->setEnv('ARCHETYPE_TEST_MYSQL_DB', 'db');
        $this->setEnv('ARCHETYPE_TEST_MYSQL_USER', 'user');

        $tool = new CiE2eTool(dirname(__DIR__, 2));
        $plan = $tool->buildPlan(new CiE2eOptions());

        self::assertFalse($plan->skip);
        self::assertNull($plan->skipReason);
        self::assertNotNull($plan->commands);
        self::assertNotSame([], $plan->commands);
        self::assertCount(count((new CiE2eOptions())->requiredTests), $plan->commands);
        self::assertNotNull($plan->commandSignatures);
        self::assertCount(count((new CiE2eOptions())->requiredTests), $plan->commandSignatures);

        $first = $plan->commands[0];
        self::assertSame(PHP_BINARY, $first[0]);
        self::assertStringContainsString('vendor/bin/phpunit', $first[1]);
        self::assertSame('--colors=always', $first[2]);
        self::assertStringContainsString('tests/E2E/', $first[3]);
        self::assertSame($first[1], $plan->commandSignatures[0]['phpunit']['path'] ?? null);
        self::assertSame($first[3], $plan->commandSignatures[0]['target']['path'] ?? null);

        $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
        $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_DB', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_USER', null);
    }

    public function testBuildPlanSkipsWhenOnlyOneDbInMatrixMode(): void
    {
        $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
        $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
        $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');
        $this->setEnv('ARCHETYPE_TEST_MYSQL_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_DB', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_USER', null);

        $tool = new CiE2eTool(dirname(__DIR__, 2));
        $plan = $tool->buildPlan(new CiE2eOptions());

        self::assertTrue($plan->skip);
        self::assertSame('missing DB env for matrix (requires both PG and MySQL)', $plan->skipReason);
        self::assertNull($plan->commands);

        $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
        $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
    }

    public function testBuildPlanAllowsSingleDbWhenConfigured(): void
    {
        $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
        $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
        $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');
        $this->setEnv('ARCHETYPE_TEST_MYSQL_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_DB', null);
        $this->setEnv('ARCHETYPE_TEST_MYSQL_USER', null);

        $tool = new CiE2eTool(dirname(__DIR__, 2));
        $plan = $tool->buildPlan(new CiE2eOptions(requireBothDbs: false));

        self::assertFalse($plan->skip);
        self::assertNotNull($plan->commands);

        $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
        $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
        $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
    }

    public function testBuildPlanRejectsTestsPathOutsideRepoRoot(): void
    {
        $base = sys_get_temp_dir() . '/archetype-ci-e2e-' . bin2hex(random_bytes(6));
        $repo = $base . '/repo';

        try {
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
            $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
            $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');

            mkdir($repo . '/vendor/bin', 0775, true);
            file_put_contents($repo . '/vendor/bin/phpunit', "<?php\n");
            mkdir($base . '/outside', 0775, true);

            $tool = new CiE2eTool($repo);

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('escapes repoRoot');

            $tool->buildPlan(new CiE2eOptions(
                requireBothDbs: false,
                requiredTests: [],
                testsPath: '../outside',
            ));
        } finally {
            $this->rmrf($base);
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
            $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
            $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        }
    }

    public function testBuildPlanRejectsRequiredTestOutsideRepoRoot(): void
    {
        $base = sys_get_temp_dir() . '/archetype-ci-e2e-' . bin2hex(random_bytes(6));
        $repo = $base . '/repo';

        try {
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
            $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
            $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');

            mkdir($repo . '/vendor/bin', 0775, true);
            file_put_contents($repo . '/vendor/bin/phpunit', "<?php\n");
            file_put_contents($base . '/outside.php', "<?php\n");

            $tool = new CiE2eTool($repo);

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('escapes repoRoot');

            $tool->buildPlan(new CiE2eOptions(
                requireBothDbs: false,
                requiredTests: ['../outside.php'],
            ));
        } finally {
            $this->rmrf($base);
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
            $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
            $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        }
    }

    public function testBuildPlanPinsCanonicalTargetPathAgainstPostPlanRebind(): void
    {
        $base = sys_get_temp_dir() . '/archetype-ci-e2e-' . bin2hex(random_bytes(6));
        $repo = $base . '/repo';

        try {
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
            $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
            $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');

            mkdir($repo . '/vendor/bin', 0775, true);
            file_put_contents($repo . '/vendor/bin/phpunit', "<?php\n");
            mkdir($repo . '/tests/E2E', 0775, true);
            file_put_contents($repo . '/tests/E2E/RebindTargetTest.php', "<?php\n");
            file_put_contents($base . '/outside.php', "<?php\n");

            $target = $repo . '/tests/E2E/RebindTargetTest.php';
            $expectedReal = realpath($target);
            self::assertIsString($expectedReal);

            $tool = new CiE2eTool($repo);
            $plan = $tool->buildPlan(new CiE2eOptions(
                requireBothDbs: false,
                requiredTests: ['tests/E2E/RebindTargetTest.php'],
            ));

            self::assertFalse($plan->skip);
            self::assertNotNull($plan->commands);
            self::assertCount(1, $plan->commands);
            self::assertSame($expectedReal, $plan->commands[0][3] ?? null);

            @unlink($target);
            symlink($base . '/outside.php', $target);

            self::assertSame($expectedReal, $plan->commands[0][3] ?? null);
            self::assertNotSame(realpath($target), $plan->commands[0][3] ?? null);
        } finally {
            $this->rmrf($base);
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
            $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
            $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        }
    }

    public function testRevalidatePlannedCommandRejectsTargetSymlinkSwapAfterPlan(): void
    {
        $base = sys_get_temp_dir() . '/archetype-ci-e2e-' . bin2hex(random_bytes(6));
        $repo = $base . '/repo';

        try {
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
            $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
            $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');

            mkdir($repo . '/vendor/bin', 0775, true);
            file_put_contents($repo . '/vendor/bin/phpunit', "<?php\n");
            mkdir($repo . '/tests/E2E', 0775, true);
            file_put_contents($repo . '/tests/E2E/SwapSymlinkTest.php', "<?php\n");
            file_put_contents($base . '/outside.php', "<?php\n");

            $target = $repo . '/tests/E2E/SwapSymlinkTest.php';
            $tool = new CiE2eTool($repo);
            $plan = $tool->buildPlan(new CiE2eOptions(
                requireBothDbs: false,
                requiredTests: ['tests/E2E/SwapSymlinkTest.php'],
            ));

            self::assertNotNull($plan->commands);
            self::assertNotNull($plan->commandSignatures);
            self::assertCount(1, $plan->commands);

            @unlink($target);
            symlink($base . '/outside.php', $target);

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('changed after plan validation');
            $tool->revalidatePlannedCommand($plan->commands[0], $plan->commandSignatures[0] ?? null);
        } finally {
            $this->rmrf($base);
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
            $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
            $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        }
    }

    public function testRevalidatePlannedCommandRejectsTargetFileSwapAfterPlan(): void
    {
        $base = sys_get_temp_dir() . '/archetype-ci-e2e-' . bin2hex(random_bytes(6));
        $repo = $base . '/repo';

        try {
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', 'pg');
            $this->setEnv('ARCHETYPE_TEST_PG_DB', 'db');
            $this->setEnv('ARCHETYPE_TEST_PG_USER', 'user');

            mkdir($repo . '/vendor/bin', 0775, true);
            file_put_contents($repo . '/vendor/bin/phpunit', "<?php\n");
            mkdir($repo . '/tests/E2E', 0775, true);
            file_put_contents($repo . '/tests/E2E/SwapRegularTest.php', "<?php\n");

            $target = $repo . '/tests/E2E/SwapRegularTest.php';
            $tool = new CiE2eTool($repo);
            $plan = $tool->buildPlan(new CiE2eOptions(
                requireBothDbs: false,
                requiredTests: ['tests/E2E/SwapRegularTest.php'],
            ));

            self::assertNotNull($plan->commands);
            self::assertNotNull($plan->commandSignatures);
            self::assertCount(1, $plan->commands);

            @unlink($target);
            file_put_contents($target, "<?php\n// swapped\n");

            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('changed after plan validation');
            $tool->revalidatePlannedCommand($plan->commands[0], $plan->commandSignatures[0] ?? null);
        } finally {
            $this->rmrf($base);
            $this->setEnv('ARCHETYPE_TEST_PG_HOST', null);
            $this->setEnv('ARCHETYPE_TEST_PG_DB', null);
            $this->setEnv('ARCHETYPE_TEST_PG_USER', null);
        }
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            $_ENV[$name] = '';
            $_SERVER[$name] = '';
            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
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

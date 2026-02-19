<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CiE2eTool
{
    private string $repoRoot;
    private ?string $repoRootReal = null;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function buildPlan(?CiE2eOptions $options = null): CiE2ePlan
    {
        $options ??= new CiE2eOptions();

        $phpunitCandidate = $this->resolveRepoPathCandidate($options->phpunitRelativePath);
        $phpunitReal = realpath($phpunitCandidate);
        if ($phpunitReal === false || !is_file($phpunitReal)) {
            $this->fail("phpunit not found: {$phpunitCandidate}");
        }
        $this->assertWithinRepo($phpunitReal, "phpunit path escapes repoRoot: {$phpunitReal}");

        $hasPg = $this->envPresent('ARCHETYPE_TEST_PG_HOST')
            && $this->envPresent('ARCHETYPE_TEST_PG_DB')
            && $this->envPresent('ARCHETYPE_TEST_PG_USER');

        $hasMy = ($this->envPresent('ARCHETYPE_TEST_MYSQL_HOST') || $this->envPresent('ARCHETYPE_TEST_MYSQL_SOCKET'))
            && $this->envPresent('ARCHETYPE_TEST_MYSQL_DB')
            && $this->envPresent('ARCHETYPE_TEST_MYSQL_USER');

        if ($options->requireBothDbs && (!$hasPg || !$hasMy)) {
            return new CiE2ePlan(
                skip: true,
                skipReason: 'missing DB env for matrix (requires both PG and MySQL)',
                commands: null
            );
        }

        if (!$options->requireBothDbs && !$hasPg && !$hasMy) {
            return new CiE2ePlan(
                skip: true,
                skipReason: 'missing DB env',
                commands: null
            );
        }

        $targets = $this->resolveTargets($options);

        $commands = [];
        $signatures = [];
        $phpunitSig = $this->readPlannedPathSignature($phpunitReal, 'phpunit');
        foreach ($targets as $target) {
            // Use canonical target paths resolved at plan-time to avoid path-rebind between plan and execution.
            $commands[] = [
                PHP_BINARY,
                $phpunitReal,
                '--colors=always',
                $target,
            ];
            $signatures[] = [
                'phpunit' => $phpunitSig,
                'target' => $this->readPlannedPathSignature($target, 'target'),
            ];
        }

        return new CiE2ePlan(
            skip: false,
            skipReason: null,
            commands: $commands,
            commandSignatures: $signatures
        );
    }

    /**
     * @param list<string> $argv
     * @param array{
     *   phpunit:array{path:string,dev:int,ino:int,hash:string},
     *   target:array{path:string,dev:int,ino:int,hash:string}
     * }|null $expected
     */
    public function revalidatePlannedCommand(array $argv, ?array $expected): void
    {
        if ($expected === null) {
            $this->fail('Missing ci-e2e command validation state', ToolException::EXIT_INVALID_INPUT);
        }
        if (count($argv) < 4) {
            $this->fail('Invalid ci-e2e command shape', ToolException::EXIT_INVALID_INPUT);
        }

        $phpunitPath = (string)($argv[1] ?? '');
        $targetPath = (string)($argv[3] ?? '');

        if ($phpunitPath !== (string)$expected['phpunit']['path']) {
            $this->fail('ci-e2e phpunit path changed after plan validation', ToolException::EXIT_INVALID_INPUT);
        }
        if ($targetPath !== (string)$expected['target']['path']) {
            $this->fail('ci-e2e target path changed after plan validation', ToolException::EXIT_INVALID_INPUT);
        }

        $actualPhpunit = $this->readPlannedPathSignature($phpunitPath, 'phpunit');
        $actualTarget = $this->readPlannedPathSignature($targetPath, 'target');

        if ($actualPhpunit['dev'] !== (int)$expected['phpunit']['dev']
            || $actualPhpunit['ino'] !== (int)$expected['phpunit']['ino']
            || $actualPhpunit['hash'] !== (string)$expected['phpunit']['hash']) {
            $this->fail('ci-e2e phpunit changed after plan validation', ToolException::EXIT_INVALID_INPUT);
        }
        if ($actualTarget['dev'] !== (int)$expected['target']['dev']
            || $actualTarget['ino'] !== (int)$expected['target']['ino']
            || $actualTarget['hash'] !== (string)$expected['target']['hash']) {
            $this->fail('ci-e2e target changed after plan validation', ToolException::EXIT_INVALID_INPUT);
        }
    }

    private function envPresent(string $name): bool
    {
        $value = getenv($name);
        return $value !== false && $value !== '';
    }

    /**
     * @return list<string>
     */
    private function resolveTargets(CiE2eOptions $options): array
    {
        if ($options->requiredTests === []) {
            $target = $this->assertTargetExistsWithinRepo($options->testsPath, allowDir: true);
            return [$target];
        }

        $targets = [];
        foreach ($options->requiredTests as $path) {
            $targets[] = $this->assertTargetExistsWithinRepo($path, allowDir: false);
        }

        return $targets;
    }

    private function resolveRepoRootRealpath(): string
    {
        if ($this->repoRootReal !== null) {
            return $this->repoRootReal;
        }

        $real = realpath($this->repoRoot);
        if ($real === false || !is_dir($real)) {
            $this->fail("repoRoot not found: {$this->repoRoot}");
        }

        return $this->repoRootReal = $real;
    }

    private function resolveRepoPathCandidate(string $path): string
    {
        if ($this->isAbsolutePath($path)) {
            return $path;
        }
        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        return $this->repoRoot . DIRECTORY_SEPARATOR . ltrim($normalized, DIRECTORY_SEPARATOR);
    }

    private function assertWithinRepo(string $realPath, string $error): void
    {
        $repo = $this->resolveRepoRootRealpath();
        if ($realPath === $repo) {
            return;
        }
        if (!str_starts_with($realPath, $repo . DIRECTORY_SEPARATOR)) {
            $this->fail($error);
        }
    }

    private function assertTargetExistsWithinRepo(string $path, bool $allowDir): string
    {
        $candidate = $this->resolveRepoPathCandidate($path);
        $real = realpath($candidate);
        if ($real === false || (!is_file($real) && (!$allowDir || !is_dir($real)))) {
            $this->fail($allowDir ? "E2E target not found: {$candidate}" : "required E2E test not found: {$candidate}");
        }
        $this->assertWithinRepo($real, "E2E target escapes repoRoot: {$path}");
        return $real;
    }

    /**
     * @return array{path:string,dev:int,ino:int,hash:string}
     */
    private function readPlannedPathSignature(string $path, string $kind): array
    {
        clearstatcache(true, $path);

        if (!is_file($path) || !is_readable($path)) {
            $this->fail("ci-e2e {$kind} not readable: {$path}", ToolException::EXIT_INVALID_INPUT);
        }

        $real = realpath($path);
        if ($real === false || !is_file($real) || $real !== $path) {
            $this->fail("ci-e2e {$kind} changed after plan validation: {$path}", ToolException::EXIT_INVALID_INPUT);
        }
        $this->assertWithinRepo($real, "ci-e2e {$kind} escapes repoRoot: {$path}");

        $stat = @stat($path);
        if ($stat === false) {
            $this->fail("Failed to stat ci-e2e {$kind}: {$path}", ToolException::EXIT_INVALID_INPUT);
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            $this->fail("Failed to hash ci-e2e {$kind}: {$path}", ToolException::EXIT_INVALID_INPUT);
        }

        return [
            'path' => $path,
            'dev' => (int)$stat['dev'],
            'ino' => (int)$stat['ino'],
            'hash' => $hash,
        ];
    }

    private function isAbsolutePath(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }
        return (bool)preg_match('~^[A-Za-z]:[\\\\/]~', $path);
    }

    private function fail(string $message, int $code = 1): never
    {
        throw new ToolException($message, $code);
    }
}

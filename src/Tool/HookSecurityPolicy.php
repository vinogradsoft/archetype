<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class HookSecurityPolicy
{
    /** @var list<string> */
    private const array DEFAULT_HOOK_ENV_ALLOWLIST = [
        'PATH',
        'HOME',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'TZ',
        'TMPDIR',
        'TEMP',
        'TMP',
        'SYSTEMROOT',
        'COMSPEC',
    ];

    private const string STRICT_HOOK_SAFE_PATH = '/usr/local/bin:/usr/bin:/bin';
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_DENYLIST = [
        'PATH',
        'IFS',
        'ENV',
        'BASH_ENV',
        'LD_PRELOAD',
        'LD_LIBRARY_PATH',
        'LD_AUDIT',
        'LD_DEBUG',
        'DYLD_INSERT_LIBRARIES',
        'DYLD_LIBRARY_PATH',
        'GCONV_PATH',
        'PHPRC',
        'PHP_INI_SCAN_DIR',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_INTERPRETER_PATH_ALLOWLIST = [
        '/bin/sh',
        '/usr/bin/sh',
        '/bin/bash',
        '/usr/bin/bash',
        '/bin/dash',
        '/usr/bin/dash',
        '/bin/ash',
        '/usr/bin/ash',
        '/bin/zsh',
        '/usr/bin/zsh',
        '/usr/bin/php',
        '/usr/local/bin/php',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_PATH_ALLOWLIST = [
        '/usr/bin/env',
        '/bin/env',
    ];
    /** @var list<string> */
    private const array STRICT_HOOK_ENV_COMMAND_ALLOWLIST = [
        'sh',
        'bash',
        'dash',
        'ash',
        'zsh',
        'php',
    ];

    public function __construct(private readonly string $repoRoot)
    {
    }

    public function normalizeHookPolicy(string $raw): string
    {
        $policy = strtolower(trim($raw));
        if ($policy === '') {
            $policy = 'any';
        }
        if (!in_array($policy, ['any', 'repo', 'repo-strict'], true)) {
            throw new ToolException(
                "Invalid --hook-policy, expected any|repo|repo-strict (got '{$raw}')",
                ToolException::EXIT_INVALID_INPUT
            );
        }
        return $policy;
    }

    /**
     * @param list<string> $rawAllowRoots
     * @return list<string>
     */
    public function normalizeHookAllowedRoots(array $rawAllowRoots, string $hookPolicy): array
    {
        if ($rawAllowRoots === []) {
            return [];
        }

        $repoRoot = null;
        $repoPrefix = null;
        if ($hookPolicy !== 'any') {
            $repoRootValue = trim($this->repoRoot);
            if ($repoRootValue === '') {
                throw new ToolException(
                    sprintf("Schema hook policy '%s' requires non-empty repoRoot for --hook-allow-root", $hookPolicy),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $repoReal = realpath($repoRootValue);
            if ($repoReal !== false) {
                $repoRootValue = $repoReal;
            }
            $repoRoot = rtrim($repoRootValue, DIRECTORY_SEPARATOR);
            if ($repoRoot === '') {
                $repoRoot = DIRECTORY_SEPARATOR;
            }
            $repoPrefix = $repoRoot . DIRECTORY_SEPARATOR;
        }

        $normalized = [];
        foreach ($rawAllowRoots as $rawRoot) {
            $entry = trim($rawRoot);
            if ($entry === '') {
                throw new ToolException('Invalid --hook-allow-root entry: empty path', ToolException::EXIT_INVALID_INPUT);
            }

            $path = $this->resolveHookScriptPath($entry);
            $real = realpath($path);
            if ($real === false || !is_dir($real)) {
                throw new ToolException(
                    sprintf('Invalid --hook-allow-root directory not found: %s', $path),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $real = rtrim($real, DIRECTORY_SEPARATOR);
            if ($real === '') {
                $real = DIRECTORY_SEPARATOR;
            }

            if ($repoRoot !== null && $repoPrefix !== null && !$this->isPathWithinRoot($real, $repoRoot)) {
                throw new ToolException(
                    sprintf(
                        "Schema hook allow-root is outside repoRoot (policy=%s): %s",
                        $hookPolicy,
                        $real
                    ),
                    ToolException::EXIT_INVALID_INPUT
                );
            }

            $normalized[$real] = true;
        }

        return array_keys($normalized);
    }

    public function normalizeHookTimeoutSeconds(int $value, string $hookPolicy): int
    {
        $normalized = max(0, $value);
        if ($hookPolicy === 'repo-strict' && $normalized === 0) {
            throw new ToolException(
                "Schema hook policy 'repo-strict' requires --hook-timeout > 0",
                ToolException::EXIT_INVALID_INPUT
            );
        }
        return $normalized;
    }

    /**
     * @param list<string> $hooks
     * @param list<string> $hookAllowedRoots
     * @return list<string>
     */
    public function normalizeHookScripts(array $hooks, string $stage, string $hookPolicy, array $hookAllowedRoots): array
    {
        $normalized = [];
        foreach ($hooks as $raw) {
            $entry = trim($raw);
            if ($entry === '') {
                throw new ToolException(
                    sprintf('Invalid --%s-hook entry: empty path', $stage),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $path = $this->resolveHookScriptPath($entry);
            if (!is_file($path)) {
                throw new ToolException(
                    sprintf('Schema %s hook script not found: %s', $stage, $path),
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            if (!is_executable($path)) {
                throw new ToolException(
                    sprintf('Schema %s hook script is not executable: %s', $stage, $path),
                    ToolException::EXIT_INVALID_INPUT
                );
            }

            $real = realpath($path);
            if ($real !== false) {
                $path = $real;
            }
            $this->assertHookScriptAllowedByPolicy($path, $stage, $hookPolicy, $hookAllowedRoots);

            $normalized[] = $path;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param list<string> $rawAllowlist
     * @return list<string>
     */
    public function normalizeHookEnvAllowlist(array $rawAllowlist, string $hookPolicy): array
    {
        $allowed = [];
        foreach (self::DEFAULT_HOOK_ENV_ALLOWLIST as $name) {
            $allowed[$name] = true;
        }

        foreach ($rawAllowlist as $rawName) {
            $name = trim($rawName);
            if ($name === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new ToolException("Invalid --hook-env variable name: {$name}", ToolException::EXIT_INVALID_INPUT);
            }
            if ($hookPolicy === 'repo-strict' && in_array($name, self::STRICT_HOOK_ENV_DENYLIST, true)) {
                throw new ToolException(
                    "Schema hook policy 'repo-strict' disallows --hook-env variable: {$name}",
                    ToolException::EXIT_INVALID_INPUT
                );
            }
            $allowed[$name] = true;
        }

        return array_keys($allowed);
    }

    /**
     * @param list<string> $hookAllowedRoots
     */
    private function assertHookScriptWithinAllowedRoots(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots,
        int $exitCode
    ): void {
        if ($hookAllowedRoots === []) {
            return;
        }

        foreach ($hookAllowedRoots as $root) {
            if ($this->isPathWithinRoot($script, $root)) {
                return;
            }
        }

        throw new ToolException(
            sprintf(
                "Schema %s hook script is outside --hook-allow-root (policy=%s): %s",
                $stage,
                $hookPolicy,
                $script
            ),
            $exitCode
        );
    }

    private function isPathWithinRoot(string $path, string $root): bool
    {
        if ($path === $root) {
            return true;
        }
        if ($root === DIRECTORY_SEPARATOR) {
            return str_starts_with($path, DIRECTORY_SEPARATOR);
        }
        return str_starts_with($path, $root . DIRECTORY_SEPARATOR);
    }

    /**
     * @param list<string> $hookAllowedRoots
     */
    public function assertHookScriptAllowedByPolicy(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots = [],
        int $exitCode = ToolException::EXIT_INVALID_INPUT
    ): void
    {
        $this->assertHookScriptWithinAllowedRoots($script, $stage, $hookPolicy, $hookAllowedRoots, $exitCode);

        if ($hookPolicy === 'any') {
            return;
        }

        $repoRoot = trim($this->repoRoot);
        if ($repoRoot === '') {
            throw new ToolException(
                sprintf("Schema %s hook policy '%s' requires non-empty repoRoot", $stage, $hookPolicy),
                $exitCode
            );
        }
        $repoRootReal = realpath($repoRoot);
        if ($repoRootReal !== false) {
            $repoRoot = $repoRootReal;
        }
        $repoRoot = rtrim($repoRoot, DIRECTORY_SEPARATOR);
        $prefix = $repoRoot . DIRECTORY_SEPARATOR;
        if (!str_starts_with($script, $prefix)) {
            throw new ToolException(
                sprintf(
                    "Schema %s hook script is outside repoRoot (policy=%s): %s",
                    $stage,
                    $hookPolicy,
                    $script
                ),
                $exitCode
            );
        }

        if ($hookPolicy !== 'repo-strict') {
            return;
        }

        $perms = @fileperms($script);
        if ($perms === false) {
            throw new ToolException(
                sprintf("Schema %s hook script permissions could not be read: %s", $stage, $script),
                $exitCode
            );
        }
        $mode = $perms & 0o777;
        if (($mode & 0o002) !== 0) {
            throw new ToolException(
                sprintf("Schema %s hook script must not be world-writable (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        if (function_exists('posix_geteuid')) {
            $euid = (int)posix_geteuid();
            if ($euid !== 0) {
                $owner = @fileowner($script);
                if ($owner !== false && (int)$owner !== $euid) {
                    throw new ToolException(
                        sprintf(
                            "Schema %s hook script must be owned by current user (policy=%s): %s",
                            $stage,
                            $hookPolicy,
                            $script
                        ),
                        $exitCode
                    );
                }
            }
        }

        $this->assertHookShebangAllowedForStrictPolicy($script, $stage, $hookPolicy, $exitCode);
    }

    private function assertHookShebangAllowedForStrictPolicy(
        string $script,
        string $stage,
        string $hookPolicy,
        int $exitCode
    ): void {
        $fh = @fopen($script, 'rb');
        if (!is_resource($fh)) {
            throw new ToolException(
                sprintf("Schema %s hook script shebang could not be read (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $line = fgets($fh, 1024);
        fclose($fh);

        if (!is_string($line)) {
            throw new ToolException(
                sprintf("Schema %s hook script must start with shebang (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $line = trim($line);
        if (!str_starts_with($line, '#!')) {
            throw new ToolException(
                sprintf("Schema %s hook script must start with shebang (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        $spec = trim(substr($line, 2));
        if ($spec === '') {
            throw new ToolException(
                sprintf("Schema %s hook script has empty shebang interpreter (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }
        $tokens = preg_split('/\s+/', $spec);
        if (!is_array($tokens) || $tokens === [] || !is_string($tokens[0]) || $tokens[0] === '') {
            throw new ToolException(
                sprintf("Schema %s hook script has invalid shebang interpreter (policy=%s): %s", $stage, $hookPolicy, $script),
                $exitCode
            );
        }

        $interpreter = $tokens[0];
        $normalizedInterpreter = realpath($interpreter) ?: $interpreter;
        if (basename($interpreter) === 'env') {
            if (!in_array($normalizedInterpreter, self::STRICT_HOOK_ENV_PATH_ALLOWLIST, true)) {
                throw new ToolException(
                    sprintf(
                        "Schema %s hook script env interpreter is not allowed (policy=%s): %s",
                        $stage,
                        $hookPolicy,
                        $script
                    ),
                    $exitCode
                );
            }
            $command = $this->resolveEnvShebangCommand(array_slice($tokens, 1));
            if ($command === null || !in_array($command, self::STRICT_HOOK_ENV_COMMAND_ALLOWLIST, true)) {
                throw new ToolException(
                    sprintf(
                        "Schema %s hook script interpreter is not allowed (policy=%s): %s",
                        $stage,
                        $hookPolicy,
                        $script
                    ),
                    $exitCode
                );
            }
            return;
        }

        if (!in_array($normalizedInterpreter, self::STRICT_HOOK_INTERPRETER_PATH_ALLOWLIST, true)) {
            throw new ToolException(
                sprintf(
                    "Schema %s hook script interpreter is not allowed (policy=%s): %s",
                    $stage,
                    $hookPolicy,
                    $script
                ),
                $exitCode
            );
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function resolveEnvShebangCommand(array $tokens): ?string
    {
        if ($tokens === []) {
            return null;
        }

        if (($tokens[0] ?? '') === '-S') {
            $expr = trim((string)($tokens[1] ?? ''));
            if ($expr === '') {
                return null;
            }
            $parts = preg_split('/\s+/', $expr);
            if (!is_array($parts) || $parts === []) {
                return null;
            }
            return $this->extractEnvShebangCommand($parts);
        }

        return $this->extractEnvShebangCommand($tokens);
    }

    /**
     * @param list<string> $tokens
     */
    private function extractEnvShebangCommand(array $tokens): ?string
    {
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_contains($token, '=')) {
                continue;
            }
            if (str_starts_with($token, '-')) {
                continue;
            }
            return $this->normalizeEnvShebangCommandToken($token);
        }

        return null;
    }

    private function normalizeEnvShebangCommandToken(string $token): ?string
    {
        if (str_contains($token, '/') || str_contains($token, '\\')) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9._+-]+$/', $token) !== 1) {
            return null;
        }
        return $token;
    }

    /**
     * @param list<string> $hookAllowedRoots
     * @param array{dev:int,ino:int,hash:string}|null $expectedSignature Content signature captured during validation.
     */
    public function revalidateHookScriptBeforeExecution(
        string $script,
        string $stage,
        string $hookPolicy,
        array $hookAllowedRoots,
        ?array $expectedSignature = null,
    ): string
    {
        // Avoid stale realpath/stat cache after pre-hook mutates filesystem before post-hook stage.
        clearstatcache(true, $script);

        if (!is_file($script)) {
            throw new ToolException(
                sprintf('Schema %s hook script not found before execution: %s', $stage, $script),
                ToolException::EXIT_HOOK
            );
        }
        if (!is_executable($script)) {
            throw new ToolException(
                sprintf('Schema %s hook script is not executable before execution: %s', $stage, $script),
                ToolException::EXIT_HOOK
            );
        }

        $real = realpath($script);
        if ($real === false || !is_file($real) || !is_executable($real)) {
            throw new ToolException(
                sprintf('Schema %s hook script could not be resolved before execution: %s', $stage, $script),
                ToolException::EXIT_HOOK
            );
        }
        if ($real !== $script) {
            throw new ToolException(
                sprintf('Schema %s hook script changed after validation: %s', $stage, $script),
                ToolException::EXIT_HOOK
            );
        }

        $this->assertHookScriptAllowedByPolicy(
            $real,
            $stage,
            $hookPolicy,
            $hookAllowedRoots,
            ToolException::EXIT_HOOK
        );

        if ($expectedSignature !== null) {
            $actual = $this->readHookScriptSignature($real, 'before execution');
            if ($actual['dev'] !== $expectedSignature['dev']
                || $actual['ino'] !== $expectedSignature['ino']
                || $actual['hash'] !== $expectedSignature['hash']) {
                throw new ToolException(
                    sprintf('Schema %s hook script content changed after validation: %s', $stage, $script),
                    ToolException::EXIT_HOOK
                );
            }
        }

        return $real;
    }

    /**
     * Captures dev+ino+sha256 signature for anti-TOCTOU content pinning.
     *
     * @return array{dev:int,ino:int,hash:string}
     */
    public function readHookScriptSignature(string $file, string $phase): array
    {
        clearstatcache(true, $file);

        if (!is_file($file) || !is_readable($file)) {
            throw new ToolException(
                sprintf('Hook script is not readable (%s): %s', $phase, $file),
                ToolException::EXIT_HOOK
            );
        }

        $stat = @stat($file);
        if ($stat === false) {
            throw new ToolException(
                sprintf('Failed to stat hook script (%s): %s', $phase, $file),
                ToolException::EXIT_HOOK
            );
        }

        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new ToolException(
                sprintf('Failed to hash hook script (%s): %s', $phase, $file),
                ToolException::EXIT_HOOK
            );
        }

        return [
            'dev' => (int)$stat['dev'],
            'ino' => (int)$stat['ino'],
            'hash' => $hash,
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string> $hookEnvAllowlist
     * @return array<string,string>
     */
    public function buildSchemaHookEnv(
        string $stage,
        array $payload,
        array $hookEnvAllowlist,
        string $hookPolicy
    ): array
    {
        $env = [];
        foreach ($hookEnvAllowlist as $key) {
            $value = getenv($key);
            if ($value === false && isset($_ENV[$key])) {
                $value = $_ENV[$key];
            }
            if ($value === false && isset($_SERVER[$key])) {
                $value = $_SERVER[$key];
            }
            if ($value === false || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $env[$key] = (string)$value;
        }
        if ($hookPolicy === 'repo-strict' && DIRECTORY_SEPARATOR !== '\\') {
            // Keep /usr/bin/env <allowed> resolution deterministic and block PATH-based interpreter bypass.
            $env['PATH'] = self::STRICT_HOOK_SAFE_PATH;
        }

        $env['ARCHETYPE_SCHEMA_HOOK_STAGE'] = $stage;
        $env['ARCHETYPE_SCHEMA_HOOK_ACTION'] = (string)($payload['action'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_DIRECTION'] = (string)($payload['direction'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_MODE'] = (string)($payload['mode'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_MIGRATION_ID'] = (string)($payload['migrationId'] ?? '');
        $env['ARCHETYPE_SCHEMA_HOOK_STATEMENTS_TOTAL'] = (string)($payload['statementsTotal'] ?? 0);
        $env['ARCHETYPE_SCHEMA_HOOK_MANUAL_COUNT'] = (string)($payload['manualCount'] ?? 0);
        $env['ARCHETYPE_SCHEMA_HOOK_APPLIED'] = isset($payload['applied']) ? ((bool)$payload['applied'] ? '1' : '0') : '';
        $env['ARCHETYPE_SCHEMA_HOOK_SKIPPED'] = isset($payload['skipped']) ? ((bool)$payload['skipped'] ? '1' : '0') : '';
        $env['ARCHETYPE_SCHEMA_HOOK_FAILED_STATEMENTS'] = (string)($payload['failedStatements'] ?? 0);

        return $env;
    }

    private function resolveHookScriptPath(string $path): string
    {
        if ($path !== '' && ($path[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1)) {
            return $path;
        }
        $base = $this->repoRoot !== '' ? $this->repoRoot : getcwd();
        if ($base === false || $base === '') {
            return $path;
        }
        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
    }
}

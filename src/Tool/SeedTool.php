<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

final class SeedTool
{
    public function __construct(private readonly string $repoRoot = '')
    {
    }

    public function execute(SeedOptions $options): SeedResult
    {
        if ($options->inputPath === '') {
            $this->fail('Missing input path');
        }
        if ($options->pattern === '') {
            $this->fail('pattern must not be empty');
        }

        $files = $this->collectSqlFiles($options->inputPath, $options->pattern);
        if ($files === []) {
            $this->fail('No SQL files found for input: ' . $options->inputPath);
        }

        if ($options->dryRun) {
            return new SeedResult(
                dryRun: true,
                files: $files,
                appliedFiles: [],
                totalStatements: 0
            );
        }

        $fileSignatures = $this->captureSqlFileSignatures($files);

        [$client, $driver] = $this->connectDb($options->db);
        $this->applySchema($client, $driver, $options->schema);

        if ($options->truncate) {
            $this->truncateTables($client, $driver, $options->schema);
        }

        $totalStatements = 0;
        $appliedFiles = [];
        foreach ($files as $file) {
            $this->revalidateSqlFileBeforeExecution($file, $fileSignatures[$file] ?? null);
            $sql = file_get_contents($file);
            if ($sql === false) {
                $this->fail('Failed to read file: ' . $file);
            }
            $statements = $this->splitSqlStatements($sql);
            if ($statements === []) {
                continue;
            }
            foreach ($statements as $statement) {
                $client->update($statement);
                $totalStatements++;
            }
            $appliedFiles[] = new SeedFileResult($file, count($statements));
        }

        return new SeedResult(
            dryRun: false,
            files: $files,
            appliedFiles: $appliedFiles,
            totalStatements: $totalStatements
        );
    }

    /**
     * @return list<string>
     */
    private function collectSqlFiles(string $input, string $pattern): array
    {
        if (is_file($input)) {
            $real = realpath($input);
            if ($real === false || !is_file($real)) {
                $this->fail('Failed to resolve SQL file: ' . $input);
            }
            return [$real];
        }
        if (!is_dir($input)) {
            $this->fail("Input not found: {$input}");
        }

        $root = realpath($input);
        if ($root === false || !is_dir($root)) {
            $this->fail("Input directory could not be resolved: {$input}");
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $prefix = $root . DIRECTORY_SEPARATOR;
        $rootLen = strlen($root);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = (string)$file->getPathname();
            $real = realpath($path);
            if ($real === false || !is_file($real)) {
                $this->fail('Failed to resolve SQL file: ' . $path);
            }
            if ($real !== $root && !str_starts_with($real, $prefix)) {
                $this->fail('SQL file escapes input root via symlink: ' . $path);
            }

            $rel = ltrim(substr($real, $rootLen), DIRECTORY_SEPARATOR);
            if ($rel === '') {
                continue;
            }

            if (fnmatch($pattern, $rel) || fnmatch($pattern, basename($real))) {
                $files[] = $real;
            }
        }
        $files = array_values(array_unique($files));
        sort($files);
        return $files;
    }

    /**
     * @param list<string> $files
     * @return array<string, array{dev:int,ino:int,hash:string}>
     */
    private function captureSqlFileSignatures(array $files): array
    {
        $signatures = [];
        foreach ($files as $file) {
            $signatures[$file] = $this->readSqlFileSignature($file, 'validation');
        }
        return $signatures;
    }

    /**
     * @param array{dev:int,ino:int,hash:string}|null $expected
     */
    private function revalidateSqlFileBeforeExecution(string $file, ?array $expected): void
    {
        if ($expected === null) {
            $this->fail('Missing SQL file validation state: ' . $file);
        }

        $actual = $this->readSqlFileSignature($file, 'before execution');
        if ($actual['dev'] !== $expected['dev']
            || $actual['ino'] !== $expected['ino']
            || $actual['hash'] !== $expected['hash']) {
            $this->fail('SQL file changed after validation: ' . $file);
        }
    }

    /**
     * @return array{dev:int,ino:int,hash:string}
     */
    private function readSqlFileSignature(string $file, string $phase): array
    {
        clearstatcache(true, $file);

        if (!is_file($file) || !is_readable($file)) {
            $this->fail('SQL file is not readable (' . $phase . '): ' . $file);
        }

        $real = realpath($file);
        if ($real === false || !is_file($real) || $real !== $file) {
            $this->fail('SQL file changed after validation: ' . $file);
        }

        $stat = @stat($file);
        if ($stat === false) {
            $this->fail('Failed to stat SQL file (' . $phase . '): ' . $file);
        }

        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            $this->fail('Failed to hash SQL file (' . $phase . '): ' . $file);
        }

        return [
            'dev' => (int)$stat['dev'],
            'ino' => (int)$stat['ino'],
            'hash' => $hash,
        ];
    }

    /**
     * @return list<string>
     */
    private function splitSqlStatements(string $sql): array
    {
        $len = strlen($sql);
        $statements = [];
        $buffer = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '-' && $next === '-') {
                    $i += 2;
                    while ($i < $len && $sql[$i] !== "\n") {
                        $i++;
                    }
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $i += 2;
                    while ($i < $len - 1 && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                        $i++;
                    }
                    $i++;
                    continue;
                }
            }

            if ($ch === "'" && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === "'") {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                if ($inDouble && $next === '"') {
                    $buffer .= '""';
                    $i++;
                    continue;
                }
                $inDouble = !$inDouble;
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $stmt = trim($buffer);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * @return array{0:PdoClient,1:string}
     */
    private function connectDb(?string $driver): array
    {
        $registry = new ClientRegistry();
        $driver = $driver ?: $this->inferDriver();
        if ($driver === null) {
            $this->fail('Unable to infer DB driver. Provide --db pg|mysql and env.');
        }

        if ($driver === 'pg') {
            $params = $this->envParams('PG');
            $registry->registerPdoPg('default', $params);
            return [$registry->get('default'), 'pg'];
        }
        if ($driver === 'mysql') {
            $params = $this->envParams('MYSQL');
            $registry->registerPdoMy('default', $params);
            return [$registry->get('default'), 'mysql'];
        }
        $this->fail('Unsupported --db value: ' . $driver);
    }

    private function inferDriver(): ?string
    {
        if ($this->envPresent('PG')) {
            return 'pg';
        }
        if ($this->envPresent('MYSQL')) {
            return 'mysql';
        }
        return null;
    }

    private function envPresent(string $kind): bool
    {
        if ($kind === 'PG') {
            return (bool)$this->envValue('PG', 'HOST') && (bool)$this->envValue('PG', 'DB') && (bool)$this->envValue('PG', 'USER');
        }
        if ($kind === 'MYSQL') {
            return ((bool)$this->envValue('MYSQL', 'HOST') || (bool)$this->envValue('MYSQL', 'SOCKET'))
                && (bool)$this->envValue('MYSQL', 'DB')
                && (bool)$this->envValue('MYSQL', 'USER');
        }
        return false;
    }

    private function envValue(string $kind, string $name): ?string
    {
        $schema = getenv("ARCHETYPE_SCHEMA_{$kind}_{$name}");
        if ($schema !== false && $schema !== '') {
            return $schema;
        }
        $test = getenv("ARCHETYPE_TEST_{$kind}_{$name}");
        if ($test !== false && $test !== '') {
            return $test;
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function envParams(string $kind): array
    {
        if ($kind === 'PG') {
            $host = $this->envValue('PG', 'HOST');
            $db = $this->envValue('PG', 'DB');
            $user = $this->envValue('PG', 'USER');
            if (!$host || !$db || !$user) {
                $this->fail('Missing Postgres env.');
            }
            $params = [
                'host' => $host,
                'dbname' => $db,
                'username' => $user,
                'password' => (string)($this->envValue('PG', 'PASS') ?? ''),
                'connection_name' => 'default',
            ];
            $port = $this->envValue('PG', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
            $sslmode = $this->envValue('PG', 'SSLMODE');
            if ($sslmode) {
                $params['sslmode'] = $sslmode;
            }
            return $params;
        }

        $host = $this->envValue('MYSQL', 'HOST');
        $socket = $this->envValue('MYSQL', 'SOCKET');
        $db = $this->envValue('MYSQL', 'DB');
        $user = $this->envValue('MYSQL', 'USER');
        if ((!$host && !$socket) || !$db || !$user) {
            $this->fail('Missing MySQL env.');
        }
        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)($this->envValue('MYSQL', 'PASS') ?? ''),
            'connection_name' => 'default',
        ];
        if ($socket) {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = $this->envValue('MYSQL', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
        }
        $charset = $this->envValue('MYSQL', 'CHARSET');
        if ($charset) {
            $params['charset'] = $charset;
        }
        return $params;
    }

    private function applySchema(PdoClient $client, string $driver, ?string $schema): void
    {
        if ($driver === 'pg' && $schema !== null && $schema !== '') {
            $client->update('SET search_path TO ' . $this->quoteIdent($schema, $driver));
        }
    }

    private function truncateTables(PdoClient $client, string $driver, ?string $schema): void
    {
        if ($driver === 'pg') {
            $dbSchema = $schema ?: 'public';
            $rows = $client->select(
                "SELECT tablename FROM pg_tables WHERE schemaname = :schema AND tablename NOT LIKE 'pg_%' AND tablename <> 'schema_migrations'",
                ['schema' => $dbSchema]
            );
            $tables = [];
            foreach ($rows as $row) {
                $name = $row['tablename'] ?? null;
                if (is_string($name) && $name !== '') {
                    $tables[] = $name;
                }
            }
            if ($tables !== []) {
                $parts = array_map(
                    fn(string $t): string => $this->quoteIdent($dbSchema, $driver) . '.' . $this->quoteIdent($t, $driver),
                    $tables
                );
                $client->update('TRUNCATE TABLE ' . implode(', ', $parts) . ' RESTART IDENTITY CASCADE');
            }
            return;
        }

        $dbName = $schema ?: ($this->envValue('MYSQL', 'DB') ?? '');
        if ($dbName === '') {
            return;
        }
        $rows = $client->select(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = :db AND table_type = 'BASE TABLE'",
            ['db' => $dbName]
        );
        $tables = [];
        foreach ($rows as $row) {
            $name = $row['table_name'] ?? null;
            if (is_string($name) && $name !== '' && $name !== 'schema_migrations') {
                $tables[] = $name;
            }
        }
        if ($tables === []) {
            return;
        }
        $client->update('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $table) {
                $client->update('TRUNCATE TABLE ' . $this->quoteIdent($table, $driver));
            }
        } finally {
            $client->update('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function quoteIdent(string $name, string $driver): string
    {
        $quote = $driver === 'pg' ? '"' : '`';
        $escaped = str_replace($quote, $quote . $quote, $name);
        return $quote . $escaped . $quote;
    }

    private function fail(string $message, int $code = 1): never
    {
        throw new ToolException($message, $code);
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\PdoClient;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Util\LocalPath;

final class SeedTool
{
    public function execute(SeedOptions $options): SeedResult
    {
        if ($options->inputPath === '') {
            $this->fail('Missing input path');
        }
        if ($options->pattern === '') {
            $this->fail('pattern must not be empty');
        }
        if ($options->truncate && $options->schema !== null
            && (trim($options->schema) === '' || str_contains($options->schema, "\0"))) {
            $this->fail('Invalid schema for seed --truncate', ToolException::EXIT_INVALID_INPUT);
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

        $driver = DatabaseConnector::driverFromOption($options->db);
        [$client, $driver] = (new DatabaseConnector())->connect($driver);
        $this->applySchema($client, $driver, $options->schema);

        if ($options->truncate) {
            $this->truncateTables($client, $driver, $options->schema);
        }

        $totalStatements = 0;
        $appliedFiles = [];
        foreach ($files as $file) {
            $sql = $this->revalidateSqlFileBeforeExecution($file, $fileSignatures[$file] ?? null);
            $statements = $this->splitSqlStatements($sql, $driver);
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
        $root = LocalPath::resolve($input);
        if ($root === false) {
            $this->fail("Input not found: {$input}");
        }
        if (is_file($root)) {
            return [$root];
        }
        if (!is_dir($root)) {
            $this->fail("Input directory could not be resolved: {$input}");
        }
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
            $real = LocalPath::resolve($path);
            if ($real === false || !is_file($real)) {
                $this->fail('Failed to resolve SQL file: ' . $path);
            }
            if (!LocalPath::contains($root, $real)) {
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
            $identity = $this->sqlFileIdentity($file, 'validation');
            $hash = @hash_file('sha256', $file);
            if ($hash === false) {
                $this->fail('Failed to hash SQL file: ' . $file);
            }
            $signatures[$file] = $identity + ['hash' => $hash];
        }
        return $signatures;
    }

    /**
     * @param array{dev:int,ino:int,hash:string}|null $expected
     */
    private function revalidateSqlFileBeforeExecution(string $file, ?array $expected): string
    {
        if ($expected === null) {
            $this->fail('Missing SQL file validation state: ' . $file);
        }

        $actual = $this->sqlFileIdentity($file, 'before execution');
        if ($actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']) {
            $this->fail('SQL file changed after validation: ' . $file);
        }
        // Execute the bytes we verified, without reopening the file after checking the digest.
        $sql = LocalPath::read($file);
        if ($sql === false) {
            $this->fail('Failed to read file: ' . $file);
        }
        if (hash('sha256', $sql) !== $expected['hash']) {
            $this->fail('SQL file changed after validation: ' . $file);
        }
        return $sql;
    }

    /**
     * @return array{dev:int,ino:int}
     */
    private function sqlFileIdentity(string $file, string $phase): array
    {
        clearstatcache(true, $file);

        if (!LocalPath::isLocal($file) || !is_file($file) || !is_readable($file)) {
            $this->fail('SQL file is not readable (' . $phase . '): ' . $file);
        }

        $real = LocalPath::resolve($file);
        if ($real === false || !is_file($real) || $real !== $file) {
            $this->fail('SQL file changed after validation: ' . $file);
        }

        $stat = @stat($file);
        if ($stat === false) {
            $this->fail('Failed to stat SQL file (' . $phase . '): ' . $file);
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /**
     * @param 'pgsql'|'mysql' $driver
     * @return list<string>
     */
    private function splitSqlStatements(string $sql, string $driver): array
    {
        // Find separators in code, then execute the original bytes including whitespace and comments.
        try {
            $code = SqlBoundaries::codeMask($sql, $driver === 'pgsql' ? 'standard' : 'mysql', mapper: false);
        } catch (\InvalidArgumentException $error) {
            $this->fail($error->getMessage(), ToolException::EXIT_INVALID_INPUT);
        }
        $statements = [];
        $offset = 0;
        foreach (explode(';', $code) as $part) {
            $length = strlen($part);
            if (trim($part) !== '') {
                $statements[] = trim(substr($sql, $offset, $length));
            }
            $offset += $length + 1;
        }
        return $statements;
    }

    private function applySchema(PdoClient $client, string $driver, ?string $schema): void
    {
        if ($schema === null || $schema === '') {
            return;
        }
        $select = $driver === 'pgsql' ? 'SET search_path TO ' : 'USE ';
        $client->update($select . SqlIdentifiers::quoteName($driver, $schema));
    }

    private function truncateTables(PdoClient $client, string $driver, ?string $schema): void
    {
        if ($driver === 'pgsql') {
            // SET search_path silently ignores missing or inaccessible schemas.
            $selected = $client->select('SELECT pg_catalog.current_schema() AS selected_schema')[0]['selected_schema'] ?? null;
            if (!is_string($selected) || ($schema !== null && $selected !== $schema)
                || $selected === 'information_schema' || str_starts_with($selected, 'pg_')) {
                $this->fail('seed --truncate requires an accessible, non-system PostgreSQL schema.', ToolException::EXIT_INVALID_INPUT);
            }
            if ($schema === null) {
                // Unqualified seed statements must not fall through to a later search_path entry.
                $this->applySchema($client, $driver, $selected);
            }
            (new PostgresSeedTruncator())->truncate($client, $selected);
            return;
        }

        // Selecting table_name without an alias gives PDO a TABLE_NAME key on MySQL 8.
        $rows = $client->select(
            "SELECT table_name AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        );
        $tables = [];
        foreach ($rows as $row) {
            $name = $row['table_name'] ?? null;
            if (!is_string($name) || $name === '') {
                $this->fail('Missing table_name in the seed --truncate table list.', ToolException::EXIT_DB);
            }
            if ($name !== 'schema_migrations') {
                $tables[] = $name;
            }
        }
        if ($tables === []) {
            return;
        }
        $client->update('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $table) {
                $client->update('TRUNCATE TABLE ' . SqlIdentifiers::quoteName($driver, $table));
            }
        } finally {
            $client->update('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function fail(string $message, int $code = 1): never
    {
        throw new ToolException($message, $code);
    }
}

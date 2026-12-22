<?php
declare(strict_types=1);

namespace Test\Support;

/** Local snapshots and artifacts owned by one schema test. */
trait SchemaFixtures
{
    /** @var list<string> */
    private array $schemaFiles = [];
    /** @var list<string> */
    private array $planDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->schemaFiles as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        foreach ($this->planDirectories as $dir) {
            foreach (glob($dir . '/*.json') as $path) {
                unlink($path);
            }
            rmdir($dir);
        }
        parent::tearDown();
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/schema_chain_' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            self::fail('Failed to create plan directory');
        }
        $this->planDirectories[] = $dir;
        return $dir;
    }

    private function writeFile(string $content = ''): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        if ($file === false) {
            self::fail('Failed to create temp file');
        }
        $this->schemaFiles[] = $file;
        if (file_put_contents($file, $content) !== strlen($content)) {
            self::fail('Failed to write temp file');
        }
        return $file;
    }

    private function writeHookScript(string $content): string
    {
        $file = $this->writeFile($content);
        if (!chmod($file, 0700)) {
            self::fail('Failed to make the test hook executable');
        }
        return $file;
    }

    /** @param array<string,mixed> $snapshot */
    private function writeSnapshot(array $snapshot): string
    {
        return $this->writeFile(json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /** @return array{string,string} */
    private function createUsersSnapshots(?string $schema = null): array
    {
        $empty = ['driver' => 'pgsql', 'tables' => []];
        if ($schema !== null) {
            $empty['schema'] = $schema;
        }
        return [$this->writeSnapshot($empty), $this->usersSnapshot(schema: $schema)];
    }

    /** @return array{string,string} */
    private function addEmailSnapshots(?string $schema = null): array
    {
        return [$this->usersSnapshot(schema: $schema), $this->usersSnapshot('email', $schema)];
    }

    /** @return array{string,string} */
    private function renameCandidateSnapshots(?string $schema = null): array
    {
        return [$this->usersSnapshot('name', $schema), $this->usersSnapshot('full_name', $schema)];
    }

    private function usersSnapshot(?string $textColumn = null, ?string $schema = null): string
    {
        $columns = ['id' => ['type' => 'int', 'nullable' => false, 'default' => null]];
        if ($textColumn !== null) {
            $columns[$textColumn] = ['type' => 'text', 'nullable' => true, 'default' => null];
        }
        $snapshot = ['driver' => 'pgsql', 'tables' => ['users' => [
            'columns' => $columns, 'primaryKey' => ['id'], 'foreignKeys' => [], 'indexes' => [],
        ]]];
        if ($schema !== null) {
            $snapshot['schema'] = $schema;
        }
        return $this->writeSnapshot($snapshot);
    }
}

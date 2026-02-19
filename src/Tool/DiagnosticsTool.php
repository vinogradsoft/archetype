<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\ReturningCapabilityProvider;
use Archetype\Database\StatementCacheStatsProvider;
use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Diagnostics\SchemaDiagnostics;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\XmlMerge\XmlMergeException;
use Archetype\XmlMerge\XmlMergeService;

final class DiagnosticsTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(DiagnosticsOptions $options): DiagnosticsResult
    {
        $this->validateOptions($options);
        $autoloadPolicy = $this->normalizeAutoloadPolicy($options->autoloadPolicy);
        $this->requireAutoload($options->autoloadPath, $autoloadPolicy);

        $files = $this->collectXmlFiles($options->inPath);
        $merged = $this->prepareMergedInputs($files);
        $inputs = $merged['inputs'];
        $tempDir = $merged['tempDir'];

        $parser = new MapperXmlParser();
        $interfaceOverride = $options->interface !== null;
        $mappers = [];
        $parseErrors = [];
        $strictStopped = false;
        try {
            foreach ($inputs as $input) {
                try {
                    $mappers[] = $parser->parseFile(
                        $input['path'],
                        $options->interface,
                        $interfaceOverride,
                        $options->profile,
                        $options->fetchProfile
                    );
                } catch (\Throwable $e) {
                    $parseErrors[] = "[parse] {$input['source']}: " . $e->getMessage();
                    if ($options->strict) {
                        $strictStopped = true;
                        break;
                    }
                }
            }

            if ($options->strict && $parseErrors !== []) {
                return new DiagnosticsResult(
                    inputPath: $options->inPath,
                    files: $files,
                    profile: $options->profile,
                    fetchProfile: $options->fetchProfile,
                    parsedCount: count($mappers),
                    parseErrors: $parseErrors,
                    sqlSkipped: true,
                    sqlSkipReason: 'strict-parse',
                    sqlWarnings: [],
                    sqlErrors: [],
                    schemaSkipped: true,
                    schemaSkipReason: 'strict-parse',
                    schemaWarnings: [],
                    schemaErrors: [],
                    noSqlRequested: $options->noSql,
                    schemaRequested: $options->schema,
                    strict: $options->strict,
                    strictStopped: true,
                    runtimeMetrics: [],
                );
            }

            if ($options->noSql && !$options->schema) {
                return new DiagnosticsResult(
                    inputPath: $options->inPath,
                    files: $files,
                    profile: $options->profile,
                    fetchProfile: $options->fetchProfile,
                    parsedCount: count($mappers),
                    parseErrors: $parseErrors,
                    sqlSkipped: true,
                    sqlSkipReason: 'no-sql',
                    sqlWarnings: [],
                    sqlErrors: [],
                    schemaSkipped: true,
                    schemaSkipReason: 'not-requested',
                    schemaWarnings: [],
                    schemaErrors: [],
                    noSqlRequested: true,
                    schemaRequested: false,
                    strict: $options->strict,
                    strictStopped: $strictStopped,
                    runtimeMetrics: [],
                );
            }

            $registry = new ClientRegistry();
            $dbConfigured = $this->registerDiagDb($registry);
            if (!$dbConfigured) {
                return new DiagnosticsResult(
                    inputPath: $options->inPath,
                    files: $files,
                    profile: $options->profile,
                    fetchProfile: $options->fetchProfile,
                    parsedCount: count($mappers),
                    parseErrors: $parseErrors,
                    sqlSkipped: true,
                    sqlSkipReason: 'no-db',
                    sqlWarnings: [],
                    sqlErrors: [],
                    schemaSkipped: true,
                    schemaSkipReason: $options->schema ? 'no-db' : 'not-requested',
                    schemaWarnings: [],
                    schemaErrors: [],
                    noSqlRequested: $options->noSql,
                    schemaRequested: $options->schema,
                    strict: $options->strict,
                    strictStopped: $strictStopped,
                    runtimeMetrics: [],
                );
            }

            $sqlWarnings = [];
            $sqlErrors = [];
            if (!$options->noSql) {
                $sqlResult = SqlDiagnostics::validate($mappers, $registry, $options->strict);
                $sqlWarnings = $sqlResult['warnings'];
                $sqlErrors = $sqlResult['errors'];
                $strictStopped = $strictStopped || !empty($sqlResult['stopped']);
            }

            $schemaWarnings = [];
            $schemaErrors = [];
            if ($options->schema) {
                $schemaResult = SchemaDiagnostics::validate($mappers, $registry, $options->strict);
                $schemaWarnings = $schemaResult['warnings'];
                $schemaErrors = $schemaResult['errors'];
                $strictStopped = $strictStopped || !empty($schemaResult['stopped']);
            }

            $runtimeMetrics = $this->collectRuntimeMetrics($registry);

            return new DiagnosticsResult(
                inputPath: $options->inPath,
                files: $files,
                profile: $options->profile,
                fetchProfile: $options->fetchProfile,
                parsedCount: count($mappers),
                parseErrors: $parseErrors,
                sqlSkipped: $options->noSql,
                sqlSkipReason: $options->noSql ? 'no-sql' : null,
                sqlWarnings: $sqlWarnings,
                sqlErrors: $sqlErrors,
                schemaSkipped: !$options->schema,
                schemaSkipReason: !$options->schema ? 'not-requested' : null,
                schemaWarnings: $schemaWarnings,
                schemaErrors: $schemaErrors,
                noSqlRequested: $options->noSql,
                schemaRequested: $options->schema,
                strict: $options->strict,
                strictStopped: $strictStopped,
                runtimeMetrics: $runtimeMetrics,
            );
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    private function validateOptions(DiagnosticsOptions $options): void
    {
        if ($options->inPath === '') {
            $this->fail('Missing required input path');
        }
        if ($options->interface !== null && $options->interface === '') {
            $this->fail('interface must not be empty');
        }
        if ($options->profile !== null && $options->profile === '') {
            $this->fail('profile must not be empty');
        }
        if ($options->fetchProfile !== null && $options->fetchProfile === '') {
            $this->fail('fetchProfile must not be empty');
        }
    }

    /**
     * @return list<string>
     */
    private function collectXmlFiles(string $in): array
    {
        $files = [];
        if (is_file($in)) {
            $real = realpath($in);
            if ($real === false || !is_file($real)) {
                $this->fail('Failed to resolve XML file: ' . $in);
            }
            $files[] = $real;
        } elseif (is_dir($in)) {
            $root = realpath($in);
            if ($root === false || !is_dir($root)) {
                $this->fail("Input directory could not be resolved: {$in}");
            }
            $root = rtrim($root, DIRECTORY_SEPARATOR);
            $prefix = $root . DIRECTORY_SEPARATOR;

            $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iter as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'xml') {
                    $path = (string)$file->getPathname();
                    $real = realpath($path);
                    if ($real === false || !is_file($real)) {
                        $this->fail('Failed to resolve XML file: ' . $path);
                    }
                    if ($real !== $root && !str_starts_with($real, $prefix)) {
                        $this->fail('XML file escapes input root via symlink: ' . $path);
                    }
                    $files[] = $real;
                }
            }
            $files = array_values(array_unique($files));
            sort($files, SORT_STRING);
        } else {
            $this->fail("Input path not found: {$in}");
        }

        if ($files === []) {
            $this->fail('No XML files found');
        }

        return $files;
    }

    /**
     * @param list<string> $files
     * @return array{
     *   inputs:list<array{mapperKey:string,path:string,source:string}>,
     *   tempDir:string
     * }
     */
    private function prepareMergedInputs(array $files): array
    {
        try {
            $merged = (new XmlMergeService())->mergeFiles($files);
        } catch (XmlMergeException $e) {
            $this->fail($e->getMessage());
        }

        $tmpBase = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $tmpDir = $tmpBase . DIRECTORY_SEPARATOR . 'archetype-diagnostics-merge-' . bin2hex(random_bytes(8));
        if (!mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
            $this->fail("Failed to create temp directory: {$tmpDir}");
        }

        $inputs = [];
        $i = 0;
        foreach ($merged->mergedXml as $mapperKey => $xml) {
            $safe = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $mapperKey);
            if (!is_string($safe) || $safe === '') {
                $safe = 'mapper';
            }
            $path = $tmpDir . DIRECTORY_SEPARATOR . sprintf('%04d-%s.xml', $i, $safe);
            if (file_put_contents($path, $xml) === false) {
                $this->fail("Failed to write merged XML: {$path}");
            }
            $source = $merged->sourceOfMapper($mapperKey) ?? ('merged:' . $mapperKey);
            $inputs[] = [
                'mapperKey' => $mapperKey,
                'path' => $path,
                'source' => $source,
            ];
            $i++;
        }

        return [
            'inputs' => $inputs,
            'tempDir' => $tmpDir,
        ];
    }

    private function removeDirectory(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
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
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
                continue;
            }
            @unlink($full);
        }
        @rmdir($path);
    }

    private function registerDiagDb(ClientRegistry $registry): bool
    {
        $pgHost = getenv('ARCHETYPE_TEST_PG_HOST');
        $pgDb = getenv('ARCHETYPE_TEST_PG_DB');
        $pgUser = getenv('ARCHETYPE_TEST_PG_USER');
        if ($pgHost && $pgDb && $pgUser) {
            $params = [
                'host' => $pgHost,
                'dbname' => $pgDb,
                'username' => $pgUser,
                'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
                'connection_name' => 'default',
            ];
            $port = getenv('ARCHETYPE_TEST_PG_PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
            $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
            if ($sslmode) {
                $params['sslmode'] = $sslmode;
            }
            $registry->registerPdoPg('default', $params);
            return true;
        }

        $myHost = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $mySocket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        $myDb = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $myUser = getenv('ARCHETYPE_TEST_MYSQL_USER');
        if (($myHost || $mySocket) && $myDb && $myUser) {
            $params = [
                'dbname' => $myDb,
                'username' => $myUser,
                'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
                'connection_name' => 'default',
            ];
            if ($mySocket) {
                $params['unix_socket'] = $mySocket;
            } else {
                $params['host'] = $myHost;
                $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
                if ($port) {
                    $params['port'] = (int)$port;
                }
            }
            $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
            if ($charset) {
                $params['charset'] = $charset;
            }
            $registry->registerPdoMy('default', $params);
            return true;
        }

        return false;
    }

    private function fail(string $message, int $code = 1): never
    {
        throw new ToolException($message, $code);
    }

    private function requireAutoload(?string $autoloadPath, string $autoloadPolicy): void
    {
        $path = $autoloadPath ?: ($this->repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php');
        if (!is_file($path)) {
            return;
        }

        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            $this->fail('Failed to resolve autoload file: ' . $path);
        }
        if ($autoloadPolicy === 'repo' && !$this->isPathInsideRepoRoot($real)) {
            $this->fail("Autoload file escapes repository root under policy 'repo': " . $path);
        }

        require_once $real;
    }

    private function normalizeAutoloadPolicy(string $raw): string
    {
        $policy = strtolower(trim($raw));
        if ($policy === 'repo' || $policy === 'any') {
            return $policy;
        }
        $this->fail("Invalid --autoload-policy, expected repo|any (got '{$raw}')");
    }

    private function isPathInsideRepoRoot(string $path): bool
    {
        $root = realpath($this->repoRoot);
        if ($root === false || !is_dir($root)) {
            $this->fail('Repository root could not be resolved: ' . $this->repoRoot);
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $prefix = $root . DIRECTORY_SEPARATOR;

        return $path === $root || str_starts_with($path, $prefix);
    }

    /**
     * @return array{
     *   statementCache: array<string, array{
     *     enabled:bool,
     *     capacity:int,
     *     size:int,
     *     hits:int,
     *     misses:int,
     *     evictions:int,
     *     hitRatio:float
     *   }>,
     *   returning: array<string, array{
     *     status:string,
     *     mode:string,
     *     strict:bool,
     *     driver:?string,
     *     detail?:string
     *   }>,
     *   capabilities: array<string, array{
     *     transactions:bool,
     *     locks:bool,
     *     upsert:bool,
     *     returning:bool,
     *     stream:bool,
     *     bulk:bool
     *   }>,
     *   transactionExecutor: array<string, array{
     *     name:string,
     *     class:string,
     *     level:int,
     *     supportsTransactions:?bool
     *   }>
     * }
     */
    private function collectRuntimeMetrics(ClientRegistry $registry): array
    {
        $statementCache = [];
        $returning = [];
        $capabilities = [];
        $transactionExecutor = [];
        foreach ($registry->names() as $name) {
            $client = $registry->get($name);
            if (!$client instanceof StatementCacheStatsProvider) {
                // no-op
            } else {
                $statementCache[$name] = $client->statementCacheStats();
            }
            if ($client instanceof ReturningCapabilityProvider) {
                $returning[$name] = $client->returningCapability();
            }
            if ($client instanceof ProviderCapabilitiesProvider) {
                $caps = $client->providerCapabilities();
                $capabilities[$name] = [
                    'transactions' => $caps->supports(ProviderCapabilities::FEATURE_TRANSACTIONS),
                    'locks' => $caps->supports(ProviderCapabilities::FEATURE_LOCKS),
                    'upsert' => $caps->supports(ProviderCapabilities::FEATURE_UPSERT),
                    'returning' => $caps->supports(ProviderCapabilities::FEATURE_RETURNING),
                    'stream' => $caps->supports(ProviderCapabilities::FEATURE_STREAM),
                    'bulk' => $caps->supports(ProviderCapabilities::FEATURE_BULK),
                ];
            }

            $tx = $client->getTransactionManager();
            $transactionExecutor[$name] = [
                'name' => $tx->getName(),
                'class' => $tx::class,
                'level' => $tx->getLevel(),
                'supportsTransactions' => $tx instanceof TransactionCapabilitiesProvider
                    ? $tx->supportsTransactions()
                    : null,
            ];
        }

        return [
            'statementCache' => $statementCache,
            'returning' => $returning,
            'capabilities' => $capabilities,
            'transactionExecutor' => $transactionExecutor,
        ];
    }
}

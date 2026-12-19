<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\ReturningCapabilityProvider;
use Archetype\Database\StatementCacheStatsProvider;
use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Diagnostics\SchemaDiagnostics;
use Archetype\Diagnostics\SqlDiagnostics;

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
        $dialect = MappingInput::dialect($options->dialect);
        $autoloadPolicy = $this->normalizeAutoloadPolicy($options->autoloadPolicy);
        $this->requireAutoload($options->autoloadPath, $autoloadPolicy);

        $merged = (new MappingInput($options->inputPaths, ToolException::EXIT_GENERIC))->merge();
        $files = array_keys($merged->mapperKeyByFile);

        $compiler = new MappingCompiler();
        $mappings = [];
        $parseErrors = [];
        $strictStopped = false;
        foreach ($merged->mergedXml as $mapperKey => $xml) {
            try {
                $mappings[] = $compiler->compileXml(
                    $xml,
                    $options->interface,
                    $options->profile,
                    $options->fetchProfile,
                    dialect: $dialect,
                );
            } catch (\Throwable $e) {
                $parseErrors[] = '[parse] ' . MappingInput::parseError($merged, $mapperKey, $e);
                if ($options->strict) {
                    $strictStopped = true;
                    break;
                }
            }
        }

        $sqlSkipReason = $options->noSql ? 'no-sql' : null;
        $schemaSkipReason = $options->schema ? null : 'not-requested';
        $registry = null;
        if ($strictStopped) {
            $sqlSkipReason = $schemaSkipReason = 'strict-parse';
        } elseif (!$options->noSql || $options->schema) {
            $registry = new ClientRegistry();
            if (!$this->registerDiagDb($registry, $dialect)) {
                $registry = null;
                $sqlSkipReason = 'no-db';
                $schemaSkipReason ??= 'no-db';
            }
        }

        $sql = $registry !== null && $sqlSkipReason === null
            ? SqlDiagnostics::validate($mappings, $registry, $options->strict)
            : [];
        $schema = $registry !== null && $schemaSkipReason === null
            ? SchemaDiagnostics::validate(array_column($mappings, 'mapper'), $registry, $options->strict)
            : [];

        return new DiagnosticsResult(
            inputPaths: $options->inputPaths,
            files: $files,
            profile: $options->profile,
            fetchProfile: $options->fetchProfile,
            parsedCount: count($mappings),
            parseErrors: $parseErrors,
            sqlSkipped: $sqlSkipReason !== null,
            sqlSkipReason: $sqlSkipReason,
            sqlWarnings: $sql['warnings'] ?? [],
            sqlErrors: $sql['errors'] ?? [],
            schemaSkipped: $schemaSkipReason !== null,
            schemaSkipReason: $schemaSkipReason,
            schemaWarnings: $schema['warnings'] ?? [],
            schemaErrors: $schema['errors'] ?? [],
            noSqlRequested: $options->noSql,
            schemaRequested: $options->schema,
            strict: $options->strict,
            strictStopped: $strictStopped || !empty($sql['stopped']) || !empty($schema['stopped']),
            runtimeMetrics: $registry === null ? [] : $this->collectRuntimeMetrics($registry),
            dialect: $dialect?->value,
        );
    }

    private function validateOptions(DiagnosticsOptions $options): void
    {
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

    private function registerDiagDb(ClientRegistry $registry, ?SqlTarget $dialect): bool
    {
        $pgHost = getenv('ARCHETYPE_TEST_PG_HOST');
        $pgDb = getenv('ARCHETYPE_TEST_PG_DB');
        $pgUser = getenv('ARCHETYPE_TEST_PG_USER');
        if (($dialect === null || $dialect === SqlTarget::PgSql) && $pgHost && $pgDb && $pgUser) {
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
        if (($dialect === null || $dialect === SqlTarget::MySql || $dialect === SqlTarget::MariaDb)
            && ($myHost || $mySocket) && $myDb && $myUser
        ) {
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

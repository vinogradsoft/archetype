#!/usr/bin/env php
<?php
declare(strict_types=1);

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Cache\MemcachedL2CacheFactory;
use Archetype\Cache\RedisL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\TransactionExecutor;

$root = dirname(__DIR__);

require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/NoCacheBenchUser.php';
require_once __DIR__ . '/fixtures/NoCacheBenchUserRepository.php';
require_once __DIR__ . '/fixtures/CacheBenchUser.php';
require_once __DIR__ . '/fixtures/CacheBenchUserRepository.php';
require_once __DIR__ . '/fixtures/NoCacheBenchPost.php';
require_once __DIR__ . '/fixtures/NoCacheBenchComment.php';
require_once __DIR__ . '/fixtures/NoCacheBenchCollectionRepository.php';
require_once __DIR__ . '/fixtures/CacheBenchPost.php';
require_once __DIR__ . '/fixtures/CacheBenchComment.php';
require_once __DIR__ . '/fixtures/CacheBenchCollectionRepository.php';

function main(string $root): void
{
    loadDefaultEnv($root . '/.env');

    $iter = envInt('BENCH_ITER', 2000);
    $warmup = envInt('BENCH_WARMUP', 50);
    $seed = envInt('BENCH_SEED', 1);
    $collectionSize = envInt('BENCH_L2_COLLECTION_SIZE', 200);
    $ttl = envInt('BENCH_L2_TTL', 300);
    $writeEvery = envInt('BENCH_L2_WRITE_EVERY', 10);
    $backends = envList('BENCH_L2_BACKENDS', ['array', 'redis', 'memcached']);

    $countingClient = createCountingClient();
    ensureBenchMappersGenerated($root);

    try {
        benchEnvReport();
        printHeader($iter, $warmup, $seed, detectBenchDriver());

        runHotDbLane($countingClient, $seed, $iter, $warmup);
        runCollectionDbLane($countingClient, $collectionSize, $iter, $warmup);

        foreach ($backends as $backend) {
            $factory = createCacheFactory($backend, $ttl);
            if ($factory === null) {
                printf("%-20s skipped\n", 'hot-' . $backend);
                printf("  stats: backend-unavailable\n");
                printf("%-20s skipped\n", 'mixed-' . $backend);
                printf("  stats: backend-unavailable\n");
                printf("%-20s skipped\n", 'collection-' . $backend);
                printf("  stats: backend-unavailable\n");
                continue;
            }

            runHotCacheLane($backend, $countingClient, $factory, $seed, $iter, $warmup);
            runMixedCacheLane($backend, $countingClient, $factory, $seed, $iter, $warmup, $writeEvery);
            runCollectionCacheLane($backend, $countingClient, $factory, $collectionSize, $iter, $warmup);
        }
    } finally {
        cleanupBenchTable($countingClient);
        cleanupCollectionBenchTables($countingClient);
    }
}

function runHotDbLane(CountingBenchClient $client, int $seed, int $iter, int $warmup): void
{
    resetBenchTable($client, $seed);
    $client->resetCounts();

    bench(
        'hot-db',
        $iter,
        $warmup,
        static function () use ($client): void {
            $mapper = createNoCacheMapper($client);
            $mapper->getUser(1);
        },
        static function () use ($client): void {
            $client->resetCounts();
        }
    );

    printStats($client);
}

function runHotCacheLane(
    string $backend,
    CountingBenchClient $client,
    L2CacheFactory $factory,
    int $seed,
    int $iter,
    int $warmup
): void {
    resetBenchTable($client, $seed);
    $client->resetCounts();
    $logger = new BenchCacheLogger();

    bench(
        'hot-' . $backend,
        $iter,
        $warmup,
        static function () use ($client, $factory, $logger): void {
            $mapper = createCacheMapper($client, $factory, $logger);
            $mapper->getUser(1);
        },
        static function () use ($client, $logger): void {
            $client->resetCounts();
            $logger->reset();
        }
    );

    printStats($client, $logger);
}

function runMixedCacheLane(
    string $backend,
    CountingBenchClient $client,
    L2CacheFactory $factory,
    int $seed,
    int $iter,
    int $warmup,
    int $writeEvery
): void {
    resetBenchTable($client, $seed);
    $client->resetCounts();
    $logger = new BenchCacheLogger();

    bench(
        'mixed-' . $backend,
        $iter,
        $warmup,
        static function (int $i) use ($client, $factory, $logger, $writeEvery): void {
            $mapper = createCacheMapper($client, $factory, $logger);
            if ($writeEvery > 0 && $i > 0 && ($i % $writeEvery) === 0) {
                $user = new \Archetype\Bench\Cache\CacheBenchUser();
                $user->id = 1;
                $user->name = 'User ' . $i;
                $tx = $client->getTransactionManager();
                $tx->beginTransaction();
                if (method_exists($mapper, 'updateGraph')) {
                    $mapper->updateGraph($user);
                } else {
                    $mapper->updateUser($user);
                }
                $tx->commit();
                return;
            }

            $mapper->getUser(1);
        },
        static function () use ($client, $logger): void {
            $client->resetCounts();
            $logger->reset();
        }
    );

    printStats($client, $logger);
}

function runCollectionDbLane(CountingBenchClient $client, int $collectionSize, int $iter, int $warmup): void
{
    resetCollectionBenchTables($client, $collectionSize);
    $client->resetCounts();

    bench(
        'collection-db',
        $iter,
        $warmup,
        static function () use ($client): void {
            $mapper = createNoCacheCollectionMapper($client);
            $mapper->findPostsByUser(1);
        },
        static function () use ($client): void {
            $client->resetCounts();
        }
    );

    printStats($client);
}

function runCollectionCacheLane(
    string $backend,
    CountingBenchClient $client,
    L2CacheFactory $factory,
    int $collectionSize,
    int $iter,
    int $warmup
): void {
    resetCollectionBenchTables($client, $collectionSize);
    $client->resetCounts();
    $logger = new BenchCacheLogger();

    bench(
        'collection-' . $backend,
        $iter,
        $warmup,
        static function () use ($client, $factory, $logger): void {
            $mapper = createCacheCollectionMapper($client, $factory, $logger);
            $mapper->findPostsByUser(1);
        },
        static function () use ($client, $logger): void {
            $client->resetCounts();
            $logger->reset();
        }
    );

    printStats($client, $logger);
}

function bench(string $label, int $iter, int $warmup, callable $fn, ?callable $afterWarmup = null): void
{
    for ($i = 0; $i < $warmup; $i++) {
        $fn($i);
    }
    if ($afterWarmup !== null) {
        $afterWarmup();
    }

    gc_collect_cycles();
    $startNs = hrtime(true);
    $cpuStart = benchCpuMs();
    $peakBefore = memory_get_peak_usage(true);
    for ($i = 0; $i < $iter; $i++) {
        $fn($i);
    }
    $totalMs = (hrtime(true) - $startNs) / 1_000_000;
    $perMs = $iter > 0 ? $totalMs / $iter : 0.0;
    $cpuMs = benchCpuMs() - $cpuStart;
    $peakAfter = memory_get_peak_usage(true);
    $peakKb = (int)(($peakAfter - $peakBefore) / 1024);

    printf(
        "%-20s total=%9.2f ms  per=%8.4f ms  peak=%6d KB  cpu=%8.2f ms\n",
        $label,
        $totalMs,
        $perMs,
        $peakKb,
        $cpuMs
    );
}

function printStats(CountingBenchClient $client, ?BenchCacheLogger $logger = null): void
{
    $stats = sprintf(
        'selects=%d updates=%d inserts=%d deletes=%d',
        $client->selectCount(),
        $client->updateCount(),
        $client->insertCount(),
        $client->deleteCount()
    );

    if ($logger !== null) {
        $summary = $logger->summary();
        $stats .= sprintf(
            ' hits=%d misses=%d puts=%d evictions=%d regionEvictions=%d',
            $summary['hits'],
            $summary['misses'],
            $summary['puts'],
            $summary['evictions'],
            $summary['regionEvictions']
        );
    }

    echo "  stats: {$stats}\n";
}

function createNoCacheMapper(CountingBenchClient $client): object
{
    $registry = new ClientRegistry();
    $registry->register('default', static fn(): Client => $client);
    return \Archetype\Bench\NoCache\NoCacheBenchUserRegistry::create($registry);
}

function createNoCacheCollectionMapper(CountingBenchClient $client): object
{
    $registry = new ClientRegistry();
    $registry->register('default', static fn(): Client => $client);
    return \Archetype\Bench\NoCacheCollection\NoCacheBenchCollectionRegistry::create($registry);
}

function createCacheMapper(CountingBenchClient $client, L2CacheFactory $factory, BenchCacheLogger $logger): object
{
    $registry = new ClientRegistry();
    $registry->register('default', static fn(): Client => $client);
    return \Archetype\Bench\Cache\CacheBenchUserRegistry::create($registry, $factory, $logger);
}

function createCacheCollectionMapper(CountingBenchClient $client, L2CacheFactory $factory, BenchCacheLogger $logger): object
{
    $registry = new ClientRegistry();
    $registry->register('default', static fn(): Client => $client);
    return \Archetype\Bench\CacheCollection\CacheBenchCollectionRegistry::create($registry, $factory, $logger);
}

function resetBenchTable(CountingBenchClient $client, int $seed): void
{
    cleanupBenchTable($client);
    retryBenchDdl(
        $client,
        static fn() => $client->update('CREATE TABLE archetype_l2_bench_users (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)'),
        static fn() => cleanupBenchTable($client)
    );

    for ($i = 1; $i <= max(1, $seed); $i++) {
        $client->insert(
            'INSERT INTO archetype_l2_bench_users (id, name) VALUES (?, ?)',
            [$i, 'User ' . $i]
        );
    }
}

function resetCollectionBenchTables(CountingBenchClient $client, int $collectionSize): void
{
    cleanupCollectionBenchTables($client);
    retryBenchDdl(
        $client,
        static fn() => $client->update(
            'CREATE TABLE archetype_l2_bench_posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title VARCHAR(255) NOT NULL)'
        ),
        static fn() => cleanupCollectionBenchTables($client)
    );
    retryBenchDdl(
        $client,
        static fn() => $client->update(
            'CREATE TABLE archetype_l2_bench_comments (id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, body VARCHAR(255) NOT NULL)'
        ),
        static fn() => cleanupCollectionBenchTables($client)
    );
    $client->insert(
        'INSERT INTO archetype_l2_bench_posts (id, user_id, title) VALUES (?, ?, ?)',
        [1, 1, 'Bench Post']
    );

    for ($i = 1; $i <= max(1, $collectionSize); $i++) {
        $client->insert(
            'INSERT INTO archetype_l2_bench_comments (id, post_id, body) VALUES (?, ?, ?)',
            [$i, 1, 'Comment ' . $i]
        );
    }
}

function cleanupBenchTable(CountingBenchClient $client): void
{
    resetBenchTransactionState($client);
    try {
        $client->update('DROP TABLE IF EXISTS archetype_l2_bench_users CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
    try {
        $client->update('DROP TYPE IF EXISTS archetype_l2_bench_users CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
}

function cleanupCollectionBenchTables(CountingBenchClient $client): void
{
    resetBenchTransactionState($client);
    try {
        $client->update('DROP TABLE IF EXISTS archetype_l2_bench_comments CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
    try {
        $client->update('DROP TABLE IF EXISTS archetype_l2_bench_posts CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
    try {
        $client->update('DROP TYPE IF EXISTS archetype_l2_bench_comments CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
    try {
        $client->update('DROP TYPE IF EXISTS archetype_l2_bench_posts CASCADE');
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }
}

function retryBenchDdl(CountingBenchClient $client, callable $ddl, ?callable $beforeRetry = null): void
{
    resetBenchTransactionState($client);

    try {
        $ddl();
        return;
    } catch (\Throwable) {
        resetBenchTransactionState($client);
    }

    if ($beforeRetry !== null) {
        $beforeRetry();
    }
    resetBenchTransactionState($client);
    $ddl();
}

function resetBenchTransactionState(CountingBenchClient $client): void
{
    $tx = $client->getTransactionManager();
    while ($tx->getLevel() > 0) {
        try {
            if (!$tx->rollBack()) {
                break;
            }
        } catch (\Throwable) {
            break;
        }
    }
}

function ensureBenchMappersGenerated(string $root): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $parser = new MapperXmlParser();
    $generator = new StubGenerator();
    $outDir = $root . '/var/generated/bench-l2';
    $files = [];

    foreach ([
        $root . '/benchmarks/fixtures/bench-user.xml',
        $root . '/benchmarks/fixtures/bench-user-cache.xml',
        $root . '/benchmarks/fixtures/bench-post-collection.xml',
        $root . '/benchmarks/fixtures/bench-post-collection-cache.xml',
    ] as $path) {
        $mapper = $parser->parseFile($path);
        foreach ($generator->write($mapper, $outDir) as $file) {
            $files[$file] = true;
        }
    }

    foreach (array_keys($files) as $file) {
        require_once $file;
    }

    $done = true;
}

function createCountingClient(): CountingBenchClient
{
    $dbParams = benchDbParams();
    $registry = new ClientRegistry();
    if ($dbParams['driver'] === 'pgsql') {
        $registry->registerPdoPg('default', $dbParams['params']);
    } else {
        $registry->registerPdoMy('default', $dbParams['params']);
    }

    return new CountingBenchClient($registry->get('default'));
}

function createCacheFactory(string $backend, int $ttl): ?L2CacheFactory
{
    $configuration = new RegionsConfiguration($ttl, [
        'bench.users.entity' => $ttl,
        'bench.posts.comments' => $ttl,
    ]);
    $namespace = 'archetype:bench:l2:' . $backend . ':' . bin2hex(random_bytes(6));

    return match ($backend) {
        'array' => new ArrayL2CacheFactory($configuration, $namespace),
        'redis' => createRedisFactory($configuration, $namespace),
        'memcached' => createMemcachedFactory($configuration, $namespace),
        default => null,
    };
}

function createRedisFactory(RegionsConfiguration $configuration, string $namespace): ?L2CacheFactory
{
    if (!class_exists(\Redis::class)) {
        return null;
    }

    $host = envString('BENCH_REDIS_HOST', 'redis');
    $port = envInt('BENCH_REDIS_PORT', 6379);
    $password = envString('BENCH_REDIS_PASS', envString('REDIS_PASSWORD', 'secret_redis'));

    try {
        $redis = new \Redis();
        if ($redis->connect($host, $port, 1.0) !== true) {
            return null;
        }
        if ($password !== '') {
            $redis->auth($password);
        }
        $redis->ping();
        return new RedisL2CacheFactory($redis, $configuration, $namespace);
    } catch (\Throwable) {
        return null;
    }
}

function createMemcachedFactory(RegionsConfiguration $configuration, string $namespace): ?L2CacheFactory
{
    if (!class_exists(\Memcached::class)) {
        return null;
    }

    $host = envString('BENCH_MEMCACHED_HOST', 'memcached');
    $port = envInt('BENCH_MEMCACHED_PORT', 11211);

    try {
        $memcached = new \Memcached();
        if ($memcached->addServer($host, $port) !== true) {
            return null;
        }

        $probeKey = $namespace . ':probe';
        if ($memcached->set($probeKey, 'ok', 5) !== true) {
            return null;
        }
        $value = $memcached->get($probeKey);
        if ($memcached->getResultCode() !== \Memcached::RES_SUCCESS || $value !== 'ok') {
            return null;
        }
        $memcached->delete($probeKey);

        return new MemcachedL2CacheFactory($memcached, $configuration, $namespace);
    } catch (\Throwable) {
        return null;
    }
}

function benchDbParams(): array
{
    $db = strtolower(trim((string)getenv('BENCH_DB')));
    if ($db === '') {
        $db = 'pg';
    }

    if ($db === 'pg' || $db === 'postgres' || $db === 'postgresql') {
        return [
            'driver' => 'pgsql',
            'params' => [
                'host' => envString('BENCH_PG_HOST', envString('ARCHETYPE_TEST_PG_HOST', 'postgres')),
                'port' => envInt('BENCH_PG_PORT', envInt('ARCHETYPE_TEST_PG_PORT', 5432)),
                'dbname' => envString('BENCH_PG_DB', envString('ARCHETYPE_TEST_PG_DB', 'default')),
                'username' => envString('BENCH_PG_USER', envString('ARCHETYPE_TEST_PG_USER', 'default')),
                'password' => envString('BENCH_PG_PASS', envString('ARCHETYPE_TEST_PG_PASS', 'secret')),
                'sslmode' => envString('BENCH_PG_SSLMODE', envString('ARCHETYPE_TEST_PG_SSLMODE', 'disable')),
                'connection_name' => 'default',
            ],
        ];
    }

    $params = [
        'dbname' => envString('BENCH_MYSQL_DB', envString('ARCHETYPE_TEST_MYSQL_DB', 'default')),
        'username' => envString('BENCH_MYSQL_USER', envString('ARCHETYPE_TEST_MYSQL_USER', 'root')),
        'password' => envString('BENCH_MYSQL_PASS', envString('ARCHETYPE_TEST_MYSQL_PASS', 'root')),
        'charset' => envString('BENCH_MYSQL_CHARSET', envString('ARCHETYPE_TEST_MYSQL_CHARSET', 'utf8mb4')),
        'connection_name' => 'default',
    ];

    $socket = envString('BENCH_MYSQL_SOCKET', envString('ARCHETYPE_TEST_MYSQL_SOCKET', ''));
    if ($socket !== '') {
        $params['unix_socket'] = $socket;
    } else {
        $params['host'] = envString('BENCH_MYSQL_HOST', envString('ARCHETYPE_TEST_MYSQL_HOST', 'mariadb'));
        $params['port'] = envInt('BENCH_MYSQL_PORT', envInt('ARCHETYPE_TEST_MYSQL_PORT', 3306));
    }

    return ['driver' => 'mysql', 'params' => $params];
}

function detectBenchDriver(): string
{
    return benchDbParams()['driver'];
}

function loadDefaultEnv(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }

        $name = trim(substr($line, 0, $pos));
        if ($name === '' || getenv($name) !== false) {
            continue;
        }

        $value = trim(substr($line, $pos + 1));
        if ($value !== '' && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === '\'' && str_ends_with($value, '\'')))) {
            $value = substr($value, 1, -1);
        }

        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

function envList(string $name, array $default = []): array
{
    $raw = getenv($name);
    if ($raw === false || trim((string)$raw) === '') {
        return $default;
    }

    $list = [];
    foreach (explode(',', (string)$raw) as $item) {
        $value = strtolower(trim($item));
        if ($value !== '') {
            $list[] = $value;
        }
    }

    return $list === [] ? $default : array_values(array_unique($list));
}

function envInt(string $name, int $default): int
{
    $raw = getenv($name);
    if ($raw === false || trim((string)$raw) === '') {
        return $default;
    }

    return (int)$raw;
}

function envString(string $name, string $default): string
{
    $raw = getenv($name);
    if ($raw === false) {
        return $default;
    }

    $value = trim((string)$raw);
    return $value === '' ? $default : $value;
}

function benchEnvReport(): void
{
    $xdebug = 'off';
    if (extension_loaded('xdebug')) {
        $mode = trim((string)ini_get('xdebug.mode'));
        if ($mode === '' || strtolower($mode) === 'off') {
            $xdebug = 'off';
        } elseif (function_exists('xdebug_info')) {
            $modes = xdebug_info('mode');
            if (is_array($modes) && $modes !== []) {
                $xdebug = 'on(' . implode(',', $modes) . ')';
            } else {
                $xdebug = 'on(' . $mode . ')';
            }
        } else {
            $xdebug = 'on';
        }
    }

    $opcache = extension_loaded('Zend OPcache') && ini_get('opcache.enable_cli') ? 'on' : 'off';
    $jit = (string)ini_get('opcache.jit');
    $jitLabel = $jit !== '' && $jit !== '0' ? $jit : 'off';

    echo sprintf(
        "Env: php=%s sapi=%s xdebug=%s opcache=%s jit=%s mem=%s\n",
        PHP_VERSION,
        PHP_SAPI,
        $xdebug,
        $opcache,
        $jitLabel,
        ini_get('memory_limit') ?: ''
    );
}

function benchCpuMs(): float
{
    $usage = getrusage();
    if ($usage === false) {
        return 0.0;
    }

    $user = (($usage['ru_utime.tv_sec'] ?? 0) * 1000.0) + (($usage['ru_utime.tv_usec'] ?? 0) / 1000.0);
    $sys = (($usage['ru_stime.tv_sec'] ?? 0) * 1000.0) + (($usage['ru_stime.tv_usec'] ?? 0) / 1000.0);
    return $user + $sys;
}

function printHeader(int $iter, int $warmup, int $seed, string $driver): void
{
    echo "Bench DB: {$driver}\n";
    echo "Iterations: {$iter} | Warmup: {$warmup} | Seed: {$seed}\n";
    echo str_repeat('-', 72) . "\n";
}

final class CountingBenchClient implements Client
{
    private int $selects = 0;
    private int $updates = 0;
    private int $inserts = 0;
    private int $deletes = 0;

    public function __construct(
        private readonly Client $inner
    ) {
    }

    public function resetCounts(): void
    {
        $this->selects = 0;
        $this->updates = 0;
        $this->inserts = 0;
        $this->deletes = 0;
    }

    public function selectCount(): int
    {
        return $this->selects;
    }

    public function updateCount(): int
    {
        return $this->updates;
    }

    public function insertCount(): int
    {
        return $this->inserts;
    }

    public function deleteCount(): int
    {
        return $this->deletes;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $this->selects++;
        return $this->inner->select($query, $bindValues);
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        $this->selects++;
        return $this->inner->selectStream($query, $bindValues);
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        $this->inserts++;
        return $this->inner->insert($query, $bindValues);
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        $this->updates++;
        return $this->inner->update($query, $bindValues);
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        $this->deletes++;
        return $this->inner->delete($query, $bindValues);
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->inner->getTransactionManager();
    }
}

final class BenchCacheLogger implements L2CacheLogger
{
    private int $hits = 0;
    private int $misses = 0;
    private int $puts = 0;
    private int $evictions = 0;
    private int $regionEvictions = 0;

    public function reset(): void
    {
        $this->hits = 0;
        $this->misses = 0;
        $this->puts = 0;
        $this->evictions = 0;
        $this->regionEvictions = 0;
    }

    /**
     * @return array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}
     */
    public function summary(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'puts' => $this->puts,
            'evictions' => $this->evictions,
            'regionEvictions' => $this->regionEvictions,
        ];
    }

    #[\Override]
    public function hit(string $regionName, string $key): void
    {
        $this->hits++;
    }

    #[\Override]
    public function miss(string $regionName, string $key): void
    {
        $this->misses++;
    }

    #[\Override]
    public function put(string $regionName, string $key): void
    {
        $this->puts++;
    }

    #[\Override]
    public function evict(string $regionName, string $key): void
    {
        $this->evictions++;
    }

    #[\Override]
    public function evictRegion(string $regionName): void
    {
        $this->regionEvictions++;
    }
}

main($root);

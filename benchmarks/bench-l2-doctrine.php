#!/usr/bin/env php
<?php
declare(strict_types=1);

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as DbalLoggingMiddleware;
use Doctrine\ORM\Cache\CacheConfiguration;
use Doctrine\ORM\Cache\DefaultCacheFactory;
use Doctrine\ORM\Cache\Logging\StatisticsCacheLogger;
use Doctrine\ORM\Cache\RegionsConfiguration;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

$root = dirname(__DIR__);
$examplesRoot = dirname($root) . '/archetype-examples';

require_once $examplesRoot . '/vendor/autoload.php';
require_once __DIR__ . '/fixtures/DoctrineCacheBenchUser.php';

function main(string $root, string $examplesRoot): void
{
    if (!is_dir($examplesRoot) || !is_file($examplesRoot . '/vendor/autoload.php')) {
        fwrite(STDERR, "Doctrine benchmark requires ../archetype-examples with installed vendor\n");
        exit(2);
    }

    loadDefaultEnv($root . '/.env');

    $iter = envInt('BENCH_ITER', 2000);
    $warmup = envInt('BENCH_WARMUP', 50);
    $seed = envInt('BENCH_SEED', 1);
    $ttl = envInt('BENCH_L2_TTL', 300);
    $writeEvery = envInt('BENCH_L2_WRITE_EVERY', 10);
    $backends = envList('BENCH_L2_BACKENDS', ['array', 'redis', 'memcached']);
    $lockTtl = envInt('BENCH_L2_LOCK_TTL', 60);

    benchEnvReport();
    printHeader($iter, $warmup, $seed, detectBenchDriver());

    $sqlLogger = new DoctrineBenchSqlLogger();

    runHotDbLane($sqlLogger, $seed, $iter, $warmup);

    foreach ($backends as $backend) {
        $pool = createCachePool($backend, $ttl);
        if ($pool === null) {
            printf("%-20s skipped\n", 'hot-' . $backend);
            echo "  stats: backend-unavailable\n";
            printf("%-20s skipped\n", 'mixed-' . $backend);
            echo "  stats: backend-unavailable\n";
            continue;
        }

        runHotCacheLane($backend, $sqlLogger, $pool, $ttl, $lockTtl, $seed, $iter, $warmup);
        runMixedCacheLane($backend, $sqlLogger, createCachePool($backend, $ttl), $ttl, $lockTtl, $seed, $iter, $warmup, $writeEvery);
    }
}

function runHotDbLane(DoctrineBenchSqlLogger $sqlLogger, int $seed, int $iter, int $warmup): void
{
    $em = createEntityManager($sqlLogger, null);
    $conn = $em->getConnection();

    resetBenchTable($conn, $seed);
    $sqlLogger->reset();

    bench(
        'hot-db',
        $iter,
        $warmup,
        static function () use ($em): void {
            $em->find(\Archetype\Bench\Doctrine\DoctrineCacheBenchUser::class, 1);
            $em->clear();
        },
        static function () use ($sqlLogger): void {
            $sqlLogger->reset();
        }
    );

    printStats($sqlLogger, null);
    cleanupBenchTable($conn);
}

function runHotCacheLane(
    string $backend,
    DoctrineBenchSqlLogger $sqlLogger,
    ?CacheItemPoolInterface $pool,
    int $ttl,
    int $lockTtl,
    int $seed,
    int $iter,
    int $warmup
): void {
    if ($pool === null) {
        printf("%-20s skipped\n", 'hot-' . $backend);
        echo "  stats: backend-unavailable\n";
        return;
    }

    $stats = new StatisticsCacheLogger();
    $lockDir = createLockDirectory($backend);
    $em = createEntityManager($sqlLogger, configureDoctrineCache($pool, $stats, $ttl, $lockTtl, $lockDir));
    $conn = $em->getConnection();

    try {
        resetBenchTable($conn, $seed);
        $sqlLogger->reset();
        $stats->clearStats();

        bench(
            'hot-' . $backend,
            $iter,
            $warmup,
            static function () use ($em): void {
                $em->find(\Archetype\Bench\Doctrine\DoctrineCacheBenchUser::class, 1);
                $em->clear();
            },
            static function () use ($sqlLogger, $stats): void {
                $sqlLogger->reset();
                $stats->clearStats();
            }
        );

        printStats($sqlLogger, $stats);
    } finally {
        cleanupBenchTable($conn);
        deleteDirectory($lockDir);
    }
}

function runMixedCacheLane(
    string $backend,
    DoctrineBenchSqlLogger $sqlLogger,
    ?CacheItemPoolInterface $pool,
    int $ttl,
    int $lockTtl,
    int $seed,
    int $iter,
    int $warmup,
    int $writeEvery
): void {
    if ($pool === null) {
        printf("%-20s skipped\n", 'mixed-' . $backend);
        echo "  stats: backend-unavailable\n";
        return;
    }

    $stats = new StatisticsCacheLogger();
    $lockDir = createLockDirectory($backend);
    $em = createEntityManager($sqlLogger, configureDoctrineCache($pool, $stats, $ttl, $lockTtl, $lockDir));
    $conn = $em->getConnection();

    try {
        resetBenchTable($conn, $seed);
        $sqlLogger->reset();
        $stats->clearStats();

        bench(
            'mixed-' . $backend,
            $iter,
            $warmup,
            static function (int $i) use ($em, $writeEvery): void {
                if ($writeEvery > 0 && $i > 0 && ($i % $writeEvery) === 0) {
                    $user = $em->find(\Archetype\Bench\Doctrine\DoctrineCacheBenchUser::class, 1);
                    if ($user !== null) {
                        $user->name = 'User ' . $i;
                        $em->flush();
                    }
                    $em->clear();
                    return;
                }

                $em->find(\Archetype\Bench\Doctrine\DoctrineCacheBenchUser::class, 1);
                $em->clear();
            },
            static function () use ($sqlLogger, $stats): void {
                $sqlLogger->reset();
                $stats->clearStats();
            }
        );

        printStats($sqlLogger, $stats);
    } finally {
        cleanupBenchTable($conn);
        deleteDirectory($lockDir);
    }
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

function printStats(DoctrineBenchSqlLogger $sqlLogger, ?StatisticsCacheLogger $cacheLogger): void
{
    $stats = sprintf(
        'selects=%d updates=%d inserts=%d deletes=%d',
        $sqlLogger->selectCount(),
        $sqlLogger->updateCount(),
        $sqlLogger->insertCount(),
        $sqlLogger->deleteCount()
    );

    if ($cacheLogger !== null) {
        $stats .= sprintf(
            ' hits=%d misses=%d puts=%d',
            $cacheLogger->getHitCount(),
            $cacheLogger->getMissCount(),
            $cacheLogger->getPutCount()
        );
    }

    echo "  stats: {$stats}\n";
}

function createEntityManager(
    DoctrineBenchSqlLogger $sqlLogger,
    ?CacheConfiguration $cacheConfiguration
): EntityManager {
    $config = new Configuration();
    $config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/fixtures']));
    $config->setProxyDir(sys_get_temp_dir() . '/archetype-doctrine-proxies');
    $config->setProxyNamespace('ArchetypeDoctrineBenchProxies');
    $config->setAutoGenerateProxyClasses(false);
    $config->setMetadataCache(new DoctrineBenchArrayCachePool('metadata:' . bin2hex(random_bytes(4))));
    $config->setQueryCache(new DoctrineBenchArrayCachePool('query:' . bin2hex(random_bytes(4))));
    $config->setHydrationCache(new DoctrineBenchArrayCachePool('hydration:' . bin2hex(random_bytes(4))));

    if ($cacheConfiguration !== null) {
        $config->setSecondLevelCacheEnabled(true);
        $config->setSecondLevelCacheConfiguration($cacheConfiguration);
    }

    $dbalConfig = new DbalConfiguration();
    $dbalConfig->setMiddlewares([new DbalLoggingMiddleware($sqlLogger)]);

    return new EntityManager(DriverManager::getConnection(benchDbParams(), $dbalConfig), $config);
}

function configureDoctrineCache(
    CacheItemPoolInterface $pool,
    StatisticsCacheLogger $logger,
    int $ttl,
    int $lockTtl,
    string $lockDir
): CacheConfiguration {
    $regions = new RegionsConfiguration($ttl, $lockTtl);
    $regions->setLifetime('bench.users.entity', $ttl);
    $cacheFactory = new DefaultCacheFactory($regions, $pool);
    $cacheFactory->setFileLockRegionDirectory($lockDir);

    $configuration = new CacheConfiguration();
    $configuration->setRegionsConfiguration($regions);
    $configuration->setCacheFactory($cacheFactory);
    $configuration->setCacheLogger($logger);

    return $configuration;
}

function createCachePool(string $backend, int $ttl): ?CacheItemPoolInterface
{
    return match ($backend) {
        'array' => new DoctrineBenchArrayCachePool('array:' . bin2hex(random_bytes(6))),
        'redis' => createRedisPool($ttl),
        'memcached' => createMemcachedPool($ttl),
        default => null,
    };
}

function createRedisPool(int $ttl): ?CacheItemPoolInterface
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

        return new DoctrineBenchRedisCachePool($redis, 'redis:' . bin2hex(random_bytes(6)), $ttl);
    } catch (\Throwable) {
        return null;
    }
}

function createMemcachedPool(int $ttl): ?CacheItemPoolInterface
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
        $probeKey = 'archetype:bench:doctrine:probe:' . bin2hex(random_bytes(4));
        if ($memcached->set($probeKey, 'ok', 5) !== true) {
            return null;
        }
        if ($memcached->get($probeKey) !== 'ok') {
            return null;
        }
        $memcached->delete($probeKey);

        return new DoctrineBenchMemcachedCachePool($memcached, 'memcached:' . bin2hex(random_bytes(6)), $ttl);
    } catch (\Throwable) {
        return null;
    }
}

function createLockDirectory(string $backend): string
{
    $dir = sys_get_temp_dir() . '/archetype-doctrine-l2-locks-' . $backend . '-' . bin2hex(random_bytes(4));
    if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new \RuntimeException(sprintf('Unable to create lock directory: %s', $dir));
    }

    return $dir;
}

function deleteDirectory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            deleteDirectory($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

function resetBenchTable(\Doctrine\DBAL\Connection $conn, int $seed): void
{
    cleanupBenchTable($conn);
    $conn->executeStatement('CREATE TABLE archetype_l2_bench_users (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)');

    for ($i = 1; $i <= max(1, $seed); $i++) {
        $conn->executeStatement(
            'INSERT INTO archetype_l2_bench_users (id, name) VALUES (?, ?)',
            [$i, 'User ' . $i]
        );
    }
}

function cleanupBenchTable(\Doctrine\DBAL\Connection $conn): void
{
    try {
        $conn->executeStatement('DROP TABLE IF EXISTS archetype_l2_bench_users CASCADE');
    } catch (\Throwable) {
    }
    try {
        $conn->executeStatement('DROP TYPE IF EXISTS archetype_l2_bench_users CASCADE');
    } catch (\Throwable) {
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
            'driver' => 'pdo_pgsql',
            'host' => envString('BENCH_PG_HOST', envString('ARCHETYPE_TEST_PG_HOST', 'postgres')),
            'port' => envInt('BENCH_PG_PORT', envInt('ARCHETYPE_TEST_PG_PORT', 5432)),
            'dbname' => envString('BENCH_PG_DB', envString('ARCHETYPE_TEST_PG_DB', 'default')),
            'user' => envString('BENCH_PG_USER', envString('ARCHETYPE_TEST_PG_USER', 'default')),
            'password' => envString('BENCH_PG_PASS', envString('ARCHETYPE_TEST_PG_PASS', 'secret')),
            'sslmode' => envString('BENCH_PG_SSLMODE', envString('ARCHETYPE_TEST_PG_SSLMODE', 'disable')),
        ];
    }

    $params = [
        'driver' => 'pdo_mysql',
        'dbname' => envString('BENCH_MYSQL_DB', envString('ARCHETYPE_TEST_MYSQL_DB', 'default')),
        'user' => envString('BENCH_MYSQL_USER', envString('ARCHETYPE_TEST_MYSQL_USER', 'root')),
        'password' => envString('BENCH_MYSQL_PASS', envString('ARCHETYPE_TEST_MYSQL_PASS', 'root')),
        'charset' => envString('BENCH_MYSQL_CHARSET', envString('ARCHETYPE_TEST_MYSQL_CHARSET', 'utf8mb4')),
    ];

    $socket = envString('BENCH_MYSQL_SOCKET', envString('ARCHETYPE_TEST_MYSQL_SOCKET', ''));
    if ($socket !== '') {
        $params['unix_socket'] = $socket;
    } else {
        $params['host'] = envString('BENCH_MYSQL_HOST', envString('ARCHETYPE_TEST_MYSQL_HOST', 'mariadb'));
        $params['port'] = envInt('BENCH_MYSQL_PORT', envInt('ARCHETYPE_TEST_MYSQL_PORT', 3306));
    }

    return $params;
}

function detectBenchDriver(): string
{
    return benchDbParams()['driver'] === 'pdo_pgsql' ? 'pgsql' : 'mysql';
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

final class DoctrineBenchSqlLogger implements LoggerInterface
{
    private int $selects = 0;
    private int $updates = 0;
    private int $inserts = 0;
    private int $deletes = 0;

    public function reset(): void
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

    public function emergency(\Stringable|string $message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert(\Stringable|string $message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical(\Stringable|string $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error(\Stringable|string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning(\Stringable|string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice(\Stringable|string $message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info(\Stringable|string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug(\Stringable|string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $sql = isset($context['sql']) ? ltrim((string)$context['sql']) : '';
        if ($sql === '') {
            return;
        }

        $normalized = strtoupper($sql);
        if (str_starts_with($normalized, 'SELECT ') || str_starts_with($normalized, 'WITH ')) {
            $this->selects++;
            return;
        }
        if (str_starts_with($normalized, 'UPDATE ')) {
            $this->updates++;
            return;
        }
        if (str_starts_with($normalized, 'INSERT ')) {
            $this->inserts++;
            return;
        }
        if (str_starts_with($normalized, 'DELETE ')) {
            $this->deletes++;
        }
    }
}

final class DoctrineBenchCacheItem implements CacheItemInterface
{
    private mixed $value = null;
    private bool $hit;
    private ?int $expiresAt = null;

    public function __construct(
        private readonly string $key,
        bool $hit = false
    ) {
        $this->hit = $hit;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;
        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        $this->expiresAt = $expiration?->getTimestamp();
        return $this;
    }

    public function expiresAfter(\DateInterval|int|null $time): static
    {
        if ($time === null) {
            $this->expiresAt = null;
            return $this;
        }

        if ($time instanceof \DateInterval) {
            $now = new \DateTimeImmutable();
            $this->expiresAt = $now->add($time)->getTimestamp();
            return $this;
        }

        $this->expiresAt = time() + $time;
        return $this;
    }

    public function expiresAtTimestamp(): ?int
    {
        return $this->expiresAt;
    }

    public function markHit(mixed $value, ?int $expiresAt = null): void
    {
        $this->value = $value;
        $this->hit = true;
        $this->expiresAt = $expiresAt;
    }
}

abstract class AbstractDoctrineBenchCachePool implements CacheItemPoolInterface
{
    /** @var array<string, DoctrineBenchCacheItem> */
    private array $deferred = [];

    /** @var array<string, true> */
    protected array $knownKeys = [];

    public function __construct(
        protected readonly string $namespace,
        protected readonly int $defaultTtl = 0
    ) {
    }

    public function getItem(string $key): CacheItemInterface
    {
        $item = new DoctrineBenchCacheItem($key, false);
        $fetched = $this->doFetch($key);
        if ($fetched === null) {
            return $item;
        }

        $item->markHit($fetched['value'], $fetched['expiresAt']);
        return $item;
    }

    public function getItems(array $keys = []): iterable
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    public function clear(string $prefix = ''): bool
    {
        $ok = true;
        foreach (array_keys($this->knownKeys) as $key) {
            if ($prefix !== '' && !str_starts_with($key, $prefix)) {
                continue;
            }

            $ok = $this->doDelete($key) && $ok;
            unset($this->knownKeys[$key]);
        }

        return $ok;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->knownKeys[$key], $this->deferred[$key]);
        return $this->doDelete($key);
    }

    public function deleteItems(array $keys): bool
    {
        $ok = true;
        foreach ($keys as $key) {
            $ok = $this->deleteItem($key) && $ok;
        }

        return $ok;
    }

    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof DoctrineBenchCacheItem) {
            return false;
        }

        $expiresAt = $item->expiresAtTimestamp();
        if ($expiresAt === null && $this->defaultTtl > 0) {
            $expiresAt = time() + $this->defaultTtl;
        }

        $key = $item->getKey();
        $this->knownKeys[$key] = true;

        return $this->doStore($key, $item->get(), $expiresAt);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        if (!$item instanceof DoctrineBenchCacheItem) {
            return false;
        }

        $this->deferred[$item->getKey()] = $item;
        return true;
    }

    public function commit(): bool
    {
        $ok = true;
        foreach ($this->deferred as $key => $item) {
            $ok = $this->save($item) && $ok;
            unset($this->deferred[$key]);
        }

        return $ok;
    }

    abstract protected function doStore(string $key, mixed $value, ?int $expiresAt): bool;

    /**
     * @return array{value:mixed, expiresAt:?int}|null
     */
    abstract protected function doFetch(string $key): ?array;

    abstract protected function doDelete(string $key): bool;

    protected function qualify(string $key): string
    {
        return $this->namespace . ':' . $key;
    }
}

final class DoctrineBenchArrayCachePool extends AbstractDoctrineBenchCachePool
{
    /** @var array<string, array{payload:mixed, expiresAt:?int}> */
    private array $store = [];

    protected function doStore(string $key, mixed $value, ?int $expiresAt): bool
    {
        $this->store[$key] = ['payload' => $value, 'expiresAt' => $expiresAt];
        return true;
    }

    protected function doFetch(string $key): ?array
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        $entry = $this->store[$key];
        if ($entry['expiresAt'] !== null && $entry['expiresAt'] <= time()) {
            unset($this->store[$key], $this->knownKeys[$key]);
            return null;
        }

        return ['value' => $entry['payload'], 'expiresAt' => $entry['expiresAt']];
    }

    protected function doDelete(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }
}

final class DoctrineBenchRedisCachePool extends AbstractDoctrineBenchCachePool
{
    public function __construct(
        private readonly \Redis $redis,
        string $namespace,
        int $defaultTtl = 0
    ) {
        parent::__construct($namespace, $defaultTtl);
    }

    protected function doStore(string $key, mixed $value, ?int $expiresAt): bool
    {
        $payload = serialize($value);
        $qualified = $this->qualify($key);

        if ($expiresAt !== null) {
            $ttl = max(1, $expiresAt - time());
            return $this->redis->setEx($qualified, $ttl, $payload);
        }

        return $this->redis->set($qualified, $payload);
    }

    protected function doFetch(string $key): ?array
    {
        $value = $this->redis->get($this->qualify($key));
        if ($value === false) {
            return null;
        }

        return ['value' => unserialize($value), 'expiresAt' => null];
    }

    protected function doDelete(string $key): bool
    {
        $this->redis->del($this->qualify($key));
        return true;
    }
}

final class DoctrineBenchMemcachedCachePool extends AbstractDoctrineBenchCachePool
{
    public function __construct(
        private readonly \Memcached $memcached,
        string $namespace,
        int $defaultTtl = 0
    ) {
        parent::__construct($namespace, $defaultTtl);
    }

    protected function doStore(string $key, mixed $value, ?int $expiresAt): bool
    {
        $ttl = 0;
        if ($expiresAt !== null) {
            $ttl = max(1, $expiresAt - time());
        }

        return $this->memcached->set($this->qualify($key), serialize($value), $ttl);
    }

    protected function doFetch(string $key): ?array
    {
        $value = $this->memcached->get($this->qualify($key));
        if ($this->memcached->getResultCode() !== \Memcached::RES_SUCCESS) {
            return null;
        }

        return ['value' => unserialize((string)$value), 'expiresAt' => null];
    }

    protected function doDelete(string $key): bool
    {
        $this->memcached->delete($this->qualify($key));
        $code = $this->memcached->getResultCode();
        return $code === \Memcached::RES_SUCCESS || $code === \Memcached::RES_NOTFOUND;
    }
}

main($root, $examplesRoot);

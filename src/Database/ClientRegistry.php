<?php
declare(strict_types=1);

namespace Archetype\Database;

class ClientRegistry implements ClientRegistryInterface, ClientRegistrarInterface, BuiltInClientRegistrarInterface
{
    /** @var array<string, \Closure(self, string, array<string, mixed>):void> */
    private array $providers = [];

    /** @var array<string, \Closure(self): mixed> Factory results are checked before caching. */
    private array $factories = [];

    /** @var array<string, Client> */
    private array $instances = [];

    /** @var array<string, array<string, true>> Each client and the names its factory resolved, transitively. */
    private array $dependencies = [];

    /** @var array<string, array<string, true>> Live factory calls, in dependency order. */
    private array $resolving = [];

    private readonly HttpClientFactory $httpFactory;

    public function __construct(
        /**
         * Shared HTTP transport for all HTTP clients.
         * Accepts either HttpTransportInterface or legacy object client with post().
         */
        ?object $sharedHttp = null,
        ?callable $dnsResolver = null
    )
    {
        $this->httpFactory = new HttpClientFactory($sharedHttp, $dnsResolver);
        $this->registerDefaultProviders();
    }

    /** @param callable():Client $factory */
    #[\Override]
    public function register(string $name, callable $factory): void
    {
        $this->define($name, static fn(self $_) => $factory());
    }

    /**
     * Pass the registry at resolution time. Capturing it in its own factories
     * would keep open connections alive until the next cycle collection.
     * @param \Closure(self): mixed $factory
     */
    private function define(string $name, \Closure $factory): void
    {
        if (isset($this->factories[$name])) {
            foreach ($this->resolving as $names) {
                if (isset($names[$name])) {
                    throw new \LogicException("Cannot replace client '{$name}' while resolving its dependencies.");
                }
            }
            $affected = [];
            foreach ($this->dependencies as $owner => $names) {
                if (!isset($names[$name])) {
                    continue;
                }
                if ($this->instances[$owner]->getTransactionManager()->getLevel() > 0) {
                    throw new \LogicException("Cannot replace '{$name}' during a transaction on '{$owner}'.");
                }
                $affected[] = $owner;
            }
            foreach ($affected as $owner) {
                unset($this->instances[$owner], $this->dependencies[$owner]);
            }
        }
        $this->factories[$name] = $factory;
    }

    public function registerProvider(ClientProviderInterface $provider): void
    {
        $key = $this->normalizeProviderKey($provider->key());
        if ($key === '') {
            throw new \RuntimeException('Provider key must not be empty.');
        }
        // Older providers register aliases or multiple clients and need the concrete registry.
        $this->providers[$key] = $provider->register(...);
    }

    public function hasProvider(string $key): bool
    {
        $normalized = $this->normalizeProviderKey($key);
        return $normalized !== '' && isset($this->providers[$normalized]);
    }

    /**
     * @return string[]
     */
    public function providerNames(): array
    {
        $names = array_map(strval(...), array_keys($this->providers));
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * @param array<string,mixed> $params
     */
    public function registerUsingProvider(string $providerKey, string $name, array $params): void
    {
        $normalized = $this->normalizeProviderKey($providerKey);
        $provider = $this->providers[$normalized] ?? null;
        if ($provider === null) {
            throw new \RuntimeException("Client provider '{$providerKey}' is not registered.");
        }
        $provider($this, $name, $params);
    }

    /**
     * - insert/update/delete: primary
     *
     * $registry->registerReadWrite('default', 'default_primary', 'default_replica', 1.5);
     */
    public function registerReadWrite(
        string $name,
        string $primaryName,
        ?string $replicaName = null,
        float $stickySeconds = 1.0
    ): void {
        $name = trim($name);
        $primaryName = trim($primaryName);
        $replicaName = $replicaName !== null ? trim($replicaName) : null;
        if ($name === '') {
            throw new \RuntimeException('Read/write client name must not be empty.');
        }
        if ($primaryName === '') {
            throw new \RuntimeException("Read/write client '{$name}' requires non-empty primary name.");
        }
        if ($name === $primaryName || ($replicaName !== null && $name === $replicaName)) {
            throw new \RuntimeException("Read/write client '{$name}' cannot reference itself as underlying client.");
        }
        if ($replicaName !== null && $replicaName === '') {
            $replicaName = null;
        }

        $this->define($name, static function (self $registry) use ($primaryName, $replicaName, $stickySeconds): Client {
            $primary = $registry->get($primaryName);
            $replica = $replicaName !== null ? $registry->get($replicaName) : null;
            return new ReadWriteSplitClient($primary, $replica, $stickySeconds);
        });
    }

    #[\Override]
    public function get(string $name): Client
    {
        $client = $this->instances[$name] ?? $this->resolve($name);
        if ($this->resolving !== []) {
            $parent = array_key_last($this->resolving);
            $this->resolving[$parent] += $this->dependencies[$name];
        }
        return $client;
    }

    private function resolve(string $name): Client
    {
        $factory = $this->factories[$name] ?? null;
        if ($factory === null) {
            throw new \RuntimeException("Client '{$name}' not found.");
        }
        if (isset($this->resolving[$name])) {
            $path = implode(' -> ', [...array_keys($this->resolving), $name]);
            throw new \LogicException("Circular client dependency: {$path}");
        }

        $this->resolving[$name] = [$name => true];
        try {
            $client = $factory($this);
            if (!$client instanceof Client) {
                throw new \UnexpectedValueException("Factory for '{$name}' must return a database Client.");
            }
            $this->dependencies[$name] = $this->resolving[$name];
            return $this->instances[$name] = $client;
        } finally {
            unset($this->resolving[$name]);
        }
    }

    #[\Override]
    public function has(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    /** @return string[] */
    #[\Override]
    public function names(): array
    {
        $all = array_map(strval(...), array_keys($this->factories));
        sort($all, SORT_STRING);
        return $all;
    }

    /**
     *   - 'statement_cache' => bool | 'statement_cache_size' => int
     *   - 'emulate_prepares' => bool (PDO::ATTR_EMULATE_PREPARES)
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function registerPdoPg(string $name, array $params): void
    {
        $this->registerPdo($name, $params, PgSqlPdoAccess::class);
    }

    /**
     *   - 'statement_cache' => bool | 'statement_cache_size' => int
     *   - 'emulate_prepares' => bool (PDO::ATTR_EMULATE_PREPARES)
     * @param array<string,mixed> $params
     */
    #[\Override]
    public function registerPdoMy(string $name, array $params): void
    {
        $this->registerPdo($name, $params, MySqlPdoAccess::class);
    }

    /**
     * @param array<string, mixed> $params
     * @param class-string<AbstractPdoDatabaseAccess> $accessClass
     */
    private function registerPdo(string $name, array $params, string $accessClass): void
    {
        $factory = new PdoClientFactory($accessClass);
        $this->define($name, static fn(self $_): Client => $factory->create($name, $params));
    }

    /**
     * $httpCfg:
     *   headers  (array<string,string>)
     *   oauth?   [
     *      token_url, client_id, client_secret, extra_form? (scope/audience...),
     *   ]
     * @param array<string,mixed> $httpCfg
     */
    #[\Override]
    public function registerHttp(string $name, array $httpCfg): void
    {
        $this->define($name, static fn(self $registry): Client => $registry->httpFactory->create($name, $httpCfg));
    }

    /**
     * @template T
     * @param string[] $clientNames
     * @param callable(array<string,Client>):T $fn
     * @return T
     */
    public function withTransaction(array $clientNames, callable $fn)
    {
        if ($clientNames === []) {
            throw new \RuntimeException('withTransaction requires at least one client');
        }

        $clients = [];
        $executors = [];
        foreach ($clientNames as $n) {
            $c = $this->get($n);
            $clients[$n] = $c;
            $executors[] = $c->getTransactionManager();
        }

        $composite = new CompositeTransactionManager('composite', $executors);

        if (!$composite->beginTransaction()) {
            throw new \RuntimeException('Failed to begin composite transaction');
        }

        try {
            /** @var T $result */
            $result = $fn($clients);
        } catch (\Throwable $e) {
            try {
                $composite->rollBack();
            } catch (AfterRollbackException $failure) {
                throw new AfterRollbackException($failure->callbackFailure, $e);
            } catch (\Throwable $rollback) {
                throw new \RuntimeException(
                    'Unable to confirm rollback after ' . $e::class . '. ' . $rollback->getMessage(),
                    0,
                    $e,
                );
            }
            throw $e;
        }

        if (!$composite->commit()) {
            try {
                $composite->rollBack();
            } catch (\Throwable) {
            }
            throw new \RuntimeException('Composite commit failed');
        }

        return $result;
    }

    private function registerDefaultProviders(): void
    {
        // Share stateless callbacks. Overriding a key copies the array for that registry only.
        static $defaults = [
            PdoClientFactory::PGSQL => static function (
                BuiltInClientRegistrarInterface $registry, string $name, array $params
            ): void {
                $registry->registerPdoPg($name, $params);
            },
            PdoClientFactory::MYSQL => static function (
                BuiltInClientRegistrarInterface $registry, string $name, array $params
            ): void {
                $registry->registerPdoMy($name, $params);
            },
            HttpClientFactory::KEY => static function (
                BuiltInClientRegistrarInterface $registry, string $name, array $params
            ): void {
                $registry->registerHttp($name, $params);
            },
        ];
        $this->providers = $defaults;
    }

    private function normalizeProviderKey(string $key): string
    {
        return strtolower(trim($key));
    }
}

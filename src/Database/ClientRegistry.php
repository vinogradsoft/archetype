<?php
declare(strict_types=1);

namespace Archetype\Database;

class ClientRegistry implements ClientRegistryInterface
{
    private const int DEFAULT_STATEMENT_CACHE_SIZE = 128;

    /** @var array<string, ClientProviderInterface> */
    private array $providers = [];

    /** @var array<string, \Closure(self): mixed> Factory results are checked before caching. */
    private array $factories = [];

    /** @var array<string, Client> */
    private array $instances = [];

    /** @var array<string, array<string, true>> Each client and the names its factory resolved, transitively. */
    private array $dependencies = [];

    /** @var array<string, array<string, true>> Live factory calls, in dependency order. */
    private array $resolving = [];

    private readonly HttpSecurityValidator $securityValidator;

    public function __construct(
        /**
         * Shared HTTP transport for all HTTP clients.
         * Accepts either HttpTransportInterface or legacy object client with post().
         */
        private readonly ?object $sharedHttp = null,
        ?callable $dnsResolver = null
    )
    {
        $this->securityValidator = new HttpSecurityValidator($dnsResolver);
        $this->registerDefaultProviders();
    }

    /** @param callable():Client $factory */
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
        $this->providers[$key] = $provider;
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
        $provider->register($this, $name, $params);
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
    public function registerPdoPg(string $name, array $params): void
    {
        $this->registerPdo($name, $params, PgSqlPdoAccess::class);
    }

    /**
     *   - 'statement_cache' => bool | 'statement_cache_size' => int
     *   - 'emulate_prepares' => bool (PDO::ATTR_EMULATE_PREPARES)
     * @param array<string,mixed> $params
     */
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
        $this->define($name, static function (self $registry) use ($params, $name, $accessClass): Client {
            $logger = $params['logger'] ?? null;
            if ($logger !== null && !is_callable($logger)) {
                throw new \RuntimeException("Invalid PDO logger for '{$name}': expected callable.");
            }
            $cacheSize = $registry->resolveStatementCacheSize($params);
            $returningMode = $registry->resolveReturningMode($params);
            $strictCapabilities = $registry->resolveStrictCapabilities($params);
            $access = new $accessClass($params);
            return new PdoClient($access, $logger, $cacheSize, $returningMode, $strictCapabilities);
        });
    }

    /**
     * $httpCfg:
     *   headers  (array<string,string>)
     *   oauth?   [
     *      token_url, client_id, client_secret, extra_form? (scope/audience...),
     *   ]
     * @param array<string,mixed> $httpCfg
     */
    public function registerHttp(string $name, array $httpCfg): void
    {
        $this->define($name, static function (self $registry) use ($httpCfg, $name): Client {
            $baseUri = $registry->resolveHttpUriField(
                raw: $httpCfg['base_uri'] ?? null,
                clientName: $name,
                fieldPath: 'base_uri',
                trimTrailingSlash: true,
                requiredMessage: "Http client '{$name}' misconfigured: base_uri is required"
            );
            if ($baseUri === '') {
                throw new \RuntimeException("Http client '{$name}' misconfigured: base_uri is required");
            }
            $allowPrivateNetwork = $registry->resolveAllowPrivateNetwork($httpCfg, $name);
            $strictDnsResolution = $registry->resolveStrictDnsResolution($httpCfg, $name);
            $hostAllowlist = $registry->resolveHostAllowlist($httpCfg, $name);
            $validator = $registry->securityValidator;
            $validateEndpoint = static function (string $endpointName, string $uri) use ($validator, $allowPrivateNetwork, $strictDnsResolution, $hostAllowlist, $name): void {
                $validator->validateHttpEndpoint(
                    clientName: $name,
                    endpointName: $endpointName,
                    uri: $uri,
                    allowPrivateNetwork: $allowPrivateNetwork,
                    strictDnsResolution: $strictDnsResolution,
                    hostAllowlist: $hostAllowlist
                );
            };
            $validateEndpoint('base_uri', $baseUri);

            $resolveProvider = static function (string $host, int $port) use ($validator, $allowPrivateNetwork, $strictDnsResolution, $name): array {
                return $validator->resolveValidatedIps(
                    host: $host,
                    allowPrivateNetwork: $allowPrivateNetwork,
                    strictDnsResolution: $strictDnsResolution,
                    clientName: $name,
                    endpointName: 'request',
                );
            };

            $transport = $registry->resolveHttpTransport($httpCfg, $resolveProvider);
            $headers = $registry->resolveHttpHeaders($httpCfg, $name);
            $logger = $httpCfg['logger'] ?? null;
            if ($logger !== null && !is_callable($logger)) {
                throw new \RuntimeException("Invalid HTTP logger for '{$name}': expected callable.");
            }

            $tokenProvider = null;
            if (isset($httpCfg['oauth'])) {
                $oauth = $registry->resolveOauthConfig($httpCfg['oauth'], $name);
                $tokenUrl = $registry->resolveHttpUriField(
                    raw: $oauth['token_url'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.token_url',
                    requiredMessage: "Http client '{$name}' oauth.token_url is required"
                );
                $clientId = $registry->resolveConfigStringField(
                    raw: $oauth['client_id'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.client_id',
                    requiredMessage: "Http client '{$name}' oauth.client_id is required"
                );
                $clientSecret = $registry->resolveConfigStringField(
                    raw: $oauth['client_secret'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.client_secret',
                    requiredMessage: "Http client '{$name}' oauth.client_secret is required"
                );
                $extraForm = $registry->resolveOauthExtraForm($oauth, $name);
                $validateEndpoint('oauth.token_url', $tokenUrl);
                $includeErrorBodyInException = $registry->resolveOauthIncludeErrorBodyInException($oauth, $name);
                $tokenProvider = new OAuth2ClientCredentialsTokenProvider(
                    name: 'oauth2',
                    http: $transport,
                    tokenUrl: $tokenUrl,
                    clientId: $clientId,
                    clientSecret: $clientSecret,
                    extraForm: $extraForm,
                    endpointValidator: static function (string $uri) use ($validateEndpoint): void {
                        $validateEndpoint('oauth.token_url', $uri);
                    },
                    includeErrorBodyInException: $includeErrorBodyInException,
                );
            }

            $access = new SimpleHttpAccess(
                name: $httpCfg['name'] ?? 'http',
                baseUri: $baseUri,
                defaultHeaders: $headers,
                tokenProvider: $tokenProvider
            );

            return new HttpClient(
                $transport,
                $access,
                new NoopTransactionExecutor('http'),
                $logger,
                static function (string $uri) use ($validateEndpoint): void {
                    $validateEndpoint('base_uri', $uri);
                }
            );
        });
    }

    /**
     *
     *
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

    /**
     * @param array<string,mixed> $httpCfg
     */
    private function resolveHttpTransport(array $httpCfg, ?callable $resolveProvider = null): HttpTransportInterface
    {
        $transport = $httpCfg['transport'] ?? null;
        if ($transport !== null) {
            if (!$transport instanceof HttpTransportInterface) {
                throw new \RuntimeException("Http client transport must implement HttpTransportInterface.");
            }
            return $transport;
        }

        $legacyClient = $httpCfg['http_client'] ?? null;
        if ($legacyClient !== null) {
            if (!is_object($legacyClient)) {
                throw new \RuntimeException("Http client 'http_client' must be an object.");
            }
            return new ObjectHttpTransportBridge($legacyClient);
        }

        if ($this->sharedHttp === null) {
            return new NativeHttpTransport(resolveProvider: $resolveProvider);
        }
        if ($this->sharedHttp instanceof HttpTransportInterface) {
            return $this->sharedHttp;
        }
        return new ObjectHttpTransportBridge($this->sharedHttp);
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveStatementCacheSize(array $params): int
    {
        $size = $params['statement_cache_size'] ?? null;
        if (is_int($size)) {
            return max(0, $size);
        }
        if (is_string($size) && $size !== '') {
            $raw = trim($size);
            if ($raw === '') {
                return self::DEFAULT_STATEMENT_CACHE_SIZE;
            }
            if (preg_match('/^-?\d+$/', $raw) !== 1) {
                throw new \RuntimeException("Invalid statement_cache_size '{$size}'. Expected integer >= 0.");
            }
            return max(0, (int)$raw);
        }
        $enabled = $params['statement_cache'] ?? null;
        if (is_bool($enabled)) {
            return $enabled ? self::DEFAULT_STATEMENT_CACHE_SIZE : 0;
        }
        if (is_string($enabled)) {
            $flag = strtolower(trim($enabled));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return self::DEFAULT_STATEMENT_CACHE_SIZE;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return 0;
            }
        }
        return self::DEFAULT_STATEMENT_CACHE_SIZE;
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveReturningMode(array $params): string
    {
        $raw = $params['returning_mode'] ?? $params['returningMode'] ?? 'auto';
        if (!is_string($raw)) {
            return 'auto';
        }
        $mode = strtolower(trim($raw));
        if (in_array($mode, ['off', 'auto', 'on'], true)) {
            return $mode;
        }
        throw new \RuntimeException("Invalid returning_mode '{$raw}'. Allowed values: off, auto, on.");
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveStrictCapabilities(array $params): bool
    {
        $raw = $params['strict_capabilities'] ?? $params['strictCapabilities'] ?? true;
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $flag = strtolower(trim($raw));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }
        return (bool)$raw;
    }

    /**
     * @param array<string,mixed> $httpCfg
     */
    private function resolveAllowPrivateNetwork(array $httpCfg, string $clientName): bool
    {
        $raw = $httpCfg['allow_private_network'] ?? false;
        $value = $this->parseStrictBool($raw);
        if ($value !== null) {
            return $value;
        }
        throw new \RuntimeException(
            "Http client '{$clientName}' allow_private_network must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
    }

    /**
     * @param array<string,mixed> $httpCfg
     */
    private function resolveStrictDnsResolution(array $httpCfg, string $clientName): bool
    {
        $raw = $httpCfg['strict_dns_resolution'] ?? $httpCfg['strictDnsResolution'] ?? false;
        $value = $this->parseStrictBool($raw);
        if ($value !== null) {
            return $value;
        }
        throw new \RuntimeException(
            "Http client '{$clientName}' strict_dns_resolution must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
    }

    /**
     * @param array<string,mixed> $oauthCfg
     */
    private function resolveOauthIncludeErrorBodyInException(array $oauthCfg, string $clientName): bool
    {
        $raw = $oauthCfg['include_error_body_in_exception'] ?? false;
        $value = $this->parseStrictBool($raw);
        if ($value !== null) {
            return $value;
        }
        throw new \RuntimeException(
            "Http client '{$clientName}' oauth.include_error_body_in_exception must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
    }

    private function parseStrictBool(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $flag = strtolower(trim($raw));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            if ($raw == 1) {
                return true;
            }
            if ($raw == 0) {
                return false;
            }
            return null;
        }
        if ($raw === null) {
            return false;
        }

        return null;
    }

    /**
     * @return array<string,mixed>
     */
    private function resolveOauthConfig(mixed $raw, string $clientName): array
    {
        if (!is_array($raw)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' oauth must be object/array when provided"
            );
        }
        return $raw;
    }

    /**
     * @param array<string,mixed> $oauthCfg
     * @return array<string,mixed>
     */
    private function resolveOauthExtraForm(array $oauthCfg, string $clientName): array
    {
        $raw = $oauthCfg['extra_form'] ?? [];
        if (!is_array($raw)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' oauth.extra_form must be array when provided"
            );
        }
        return $raw;
    }

    private function resolveConfigStringField(
        mixed $raw,
        string $clientName,
        string $fieldPath,
        ?string $requiredMessage = null
    ): string {
        if (!is_string($raw) || $raw === '') {
            throw new \RuntimeException(
                $requiredMessage ?? "Http client '{$clientName}' {$fieldPath} is required"
            );
        }
        if ($raw !== trim($raw)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$fieldPath} must not contain leading/trailing whitespace"
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$fieldPath} contains control characters"
            );
        }

        return $raw;
    }

    private function resolveHttpUriField(
        mixed $raw,
        string $clientName,
        string $fieldPath,
        bool $trimTrailingSlash = false,
        ?string $requiredMessage = null
    ): string {
        $raw = $this->resolveConfigStringField($raw, $clientName, $fieldPath, $requiredMessage);
        if ($trimTrailingSlash) {
            return rtrim($raw, '/');
        }
        return $raw;
    }

    /**
     * @param array<string,mixed> $httpCfg
     * @return array<string,string>
     */
    private function resolveHttpHeaders(array $httpCfg, string $clientName): array
    {
        $raw = $httpCfg['headers'] ?? [];
        if (!is_array($raw)) {
            throw new \RuntimeException("Http client '{$clientName}' headers must be array when provided");
        }

        $normalized = [];
        foreach ($raw as $name => $value) {
            $normalizedName = $this->normalizeHttpHeaderName($name, $clientName);
            $normalizedValue = $this->normalizeHttpHeaderValue($value, $normalizedName, $clientName);
            $normalized[$normalizedName] = $normalizedValue;
        }

        return $normalized;
    }

    private function normalizeHttpHeaderName(mixed $raw, string $clientName): string
    {
        if (!is_string($raw)) {
            throw new \RuntimeException("Http client '{$clientName}' header name must be string");
        }
        if ($raw === '') {
            throw new \RuntimeException("Http client '{$clientName}' header name must not be empty");
        }
        if ($raw !== trim($raw)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' header name must not contain leading/trailing whitespace"
            );
        }
        if (preg_match('/^[!#$%&*+.^_`|~0-9A-Za-z-]+$/', $raw) !== 1) {
            $safeName = $this->sanitizeOneLine($raw);
            throw new \RuntimeException(
                "Http client '{$clientName}' header name '{$safeName}' contains invalid characters"
            );
        }

        return $raw;
    }

    private function normalizeHttpHeaderValue(mixed $raw, string $headerName, string $clientName): string
    {
        if (!is_scalar($raw) && $raw !== null) {
            throw new \RuntimeException(
                "Http client '{$clientName}' header '{$headerName}' value must be scalar"
            );
        }

        $normalized = (string)$raw;
        if (preg_match('/[\r\n\x00]/', $normalized) === 1) {
            throw new \RuntimeException(
                "Http client '{$clientName}' header '{$headerName}' value contains forbidden characters"
            );
        }

        return $normalized;
    }

    /**
     * @param array<string,mixed> $httpCfg
     * @return list<string>
     */
    private function resolveHostAllowlist(array $httpCfg, string $clientName): array
    {
        $raw = $httpCfg['host_allowlist'] ?? [];
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            throw new \RuntimeException("Http client '{$clientName}' host_allowlist must be array<string> or comma-separated string");
        }

        $allowlist = [];
        foreach ($raw as $value) {
            if (!is_string($value)) {
                throw new \RuntimeException("Http client '{$clientName}' host_allowlist must contain only strings");
            }
            if ($value === '') {
                continue;
            }
            if ($value !== trim($value)) {
                throw new \RuntimeException(
                    "Http client '{$clientName}' host_allowlist entries must not contain leading/trailing whitespace"
                );
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $safeValue = $this->sanitizeOneLine($value);
                throw new \RuntimeException(
                    "Http client '{$clientName}' host_allowlist entry '{$safeValue}' contains control characters"
                );
            }
            $host = strtolower($value);
            if (!$this->isValidHost($host)) {
                $safeValue = $this->sanitizeOneLine($value);
                throw new \RuntimeException("Http client '{$clientName}' host_allowlist contains invalid host '{$safeValue}'");
            }
            $allowlist[$host] = true;
        }
        return array_keys($allowlist);
    }

    private function isValidHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match('/^[a-z0-9.-]+$/', $host) === 1;
    }

    private function sanitizeOneLine(string $value, int $maxLen = 256): string
    {
        // Keep messages single-line to avoid log injection.
        $value = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $value);
        $value = preg_replace('/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', '', $value) ?? $value;
        if (strlen($value) > $maxLen) {
            return substr($value, 0, $maxLen) . '...';
        }
        return $value;
    }

    private function registerDefaultProviders(): void
    {
        $this->registerProvider(new PdoPgClientProvider());
        $this->registerProvider(new PdoMyClientProvider());
        $this->registerProvider(new HttpClientProvider());
    }

    private function normalizeProviderKey(string $key): string
    {
        return strtolower(trim($key));
    }
}

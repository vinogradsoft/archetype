<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDO;

class ClientRegistry implements ClientRegistryInterface
{
    private const int DEFAULT_STATEMENT_CACHE_SIZE = 128;

    /** @var array<string, ClientProviderInterface> */
    private array $providers = [];

    /** @var array<string, callable():Client> */
    private array $factories = [];

    /** @var array<string, Client> */
    private array $instances = [];
    /** @var null|callable(string):array<int,string> */
    private $dnsResolver = null;

    public function __construct(
        /**
         * Shared HTTP transport for all HTTP clients.
         * Accepts either HttpTransportInterface or legacy object client with post().
         */
        private readonly ?object $sharedHttp = null,
        ?callable $dnsResolver = null
    )
    {
        $this->dnsResolver = $dnsResolver;
        $this->registerDefaultProviders();
    }

    /**
     */
    public function register(string $name, callable $factory): void
    {
        $this->factories[$name] = $factory;
        unset($this->instances[$name]);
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
        $names = array_keys($this->providers);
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

        $this->register($name, function () use ($primaryName, $replicaName, $stickySeconds): Client {
            $primary = $this->get($primaryName);
            $replica = $replicaName !== null ? $this->get($replicaName) : null;
            return new ReadWriteSplitClient($primary, $replica, $stickySeconds);
        });
    }

    #[\Override]
    public function get(string $name): Client
    {
        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }
        $factory = $this->factories[$name] ?? null;
        if ($factory === null) {
            throw new \RuntimeException("Client '{$name}' not found.");
        }
        /** @var Client $client */
        $client = $factory();
        return $this->instances[$name] = $client;
    }

    #[\Override]
    public function has(string $name): bool
    {
        return isset($this->instances[$name]) || isset($this->factories[$name]);
    }

    /** @return string[] */
    #[\Override]
    public function names(): array
    {
        $all = array_unique([...array_keys($this->instances), ...array_keys($this->factories)]);
        sort($all, SORT_STRING);
        return $all;
    }

    // -----------------------
    // -----------------------

    /**
     *   - 'statement_cache' => bool | 'statement_cache_size' => int
     *   - 'emulate_prepares' => bool (PDO::ATTR_EMULATE_PREPARES)
     * @param array<string,mixed> $params
     */
    public function registerPdoPg(string $name, array $params): void
    {
        $this->register($name, function () use ($params, $name): Client {
            $logger = $params['logger'] ?? null;
            if ($logger !== null && !is_callable($logger)) {
                throw new \RuntimeException("Invalid PDO logger for '{$name}': expected callable.");
            }
            $cacheSize = $this->resolveStatementCacheSize($params);
            $returningMode = $this->resolveReturningMode($params);
            $strictCapabilities = $this->resolveStrictCapabilities($params);
            $access = new PgSqlPdoAccess($this->withDefaultPdoParams($params));
            return new PdoClient($access, $logger, $cacheSize, $returningMode, $strictCapabilities);
        });
    }

    /**
     *   - 'statement_cache' => bool | 'statement_cache_size' => int
     *   - 'emulate_prepares' => bool (PDO::ATTR_EMULATE_PREPARES)
     * @param array<string,mixed> $params
     */
    public function registerPdoMy(string $name, array $params): void
    {
        $this->register($name, function () use ($params, $name): Client {
            $logger = $params['logger'] ?? null;
            if ($logger !== null && !is_callable($logger)) {
                throw new \RuntimeException("Invalid PDO logger for '{$name}': expected callable.");
            }
            $cacheSize = $this->resolveStatementCacheSize($params);
            $returningMode = $this->resolveReturningMode($params);
            $strictCapabilities = $this->resolveStrictCapabilities($params);
            $access = new MySqlPdoAccess($this->withDefaultPdoParams($params));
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
        $this->register($name, function () use ($httpCfg, $name): Client {
            $baseUri = $this->resolveHttpUriField(
                raw: $httpCfg['base_uri'] ?? null,
                clientName: $name,
                fieldPath: 'base_uri',
                trimTrailingSlash: true,
                requiredMessage: "Http client '{$name}' misconfigured: base_uri is required"
            );
            if ($baseUri === '') {
                throw new \RuntimeException("Http client '{$name}' misconfigured: base_uri is required");
            }
            $allowPrivateNetwork = $this->resolveAllowPrivateNetwork($httpCfg, $name);
            $strictDnsResolution = $this->resolveStrictDnsResolution($httpCfg, $name);
            $hostAllowlist = $this->resolveHostAllowlist($httpCfg, $name);
            $validateEndpoint = function (string $endpointName, string $uri) use ($allowPrivateNetwork, $strictDnsResolution, $hostAllowlist, $name): void {
                $this->validateHttpEndpoint(
                    clientName: $name,
                    endpointName: $endpointName,
                    uri: $uri,
                    allowPrivateNetwork: $allowPrivateNetwork,
                    strictDnsResolution: $strictDnsResolution,
                    hostAllowlist: $hostAllowlist
                );
            };
            $validateEndpoint('base_uri', $baseUri);

            $transport = $this->resolveHttpTransport($httpCfg);
            $headers = $this->resolveHttpHeaders($httpCfg, $name);
            $logger = $httpCfg['logger'] ?? null;
            if ($logger !== null && !is_callable($logger)) {
                throw new \RuntimeException("Invalid HTTP logger for '{$name}': expected callable.");
            }

            $tokenProvider = null;
            if (isset($httpCfg['oauth'])) {
                $oauth = $this->resolveOauthConfig($httpCfg['oauth'], $name);
                $tokenUrl = $this->resolveHttpUriField(
                    raw: $oauth['token_url'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.token_url',
                    requiredMessage: "Http client '{$name}' oauth.token_url is required"
                );
                $clientId = $this->resolveConfigStringField(
                    raw: $oauth['client_id'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.client_id',
                    requiredMessage: "Http client '{$name}' oauth.client_id is required"
                );
                $clientSecret = $this->resolveConfigStringField(
                    raw: $oauth['client_secret'] ?? null,
                    clientName: $name,
                    fieldPath: 'oauth.client_secret',
                    requiredMessage: "Http client '{$name}' oauth.client_secret is required"
                );
                $extraForm = $this->resolveOauthExtraForm($oauth, $name);
                $validateEndpoint('oauth.token_url', $tokenUrl);
                $includeErrorBodyInException = $this->resolveOauthIncludeErrorBodyInException($oauth, $name);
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
            $composite->rollBack();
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

    // -----------------------
    // -----------------------

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function withDefaultPdoParams(array $params): array
    {
        $params['db_options'] ??= [];
        $params['db_attributes'] ??= [];

        $params['db_options'] += [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $params['db_attributes'] += [
        ];

        if (array_key_exists('emulate_prepares', $params)) {
            $value = $params['emulate_prepares'];
            if (is_bool($value)) {
                $params['db_options'][PDO::ATTR_EMULATE_PREPARES] = $value;
            } elseif (is_string($value)) {
                $flag = strtolower(trim($value));
                if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                    $params['db_options'][PDO::ATTR_EMULATE_PREPARES] = true;
                } elseif (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                    $params['db_options'][PDO::ATTR_EMULATE_PREPARES] = false;
                }
            } elseif ($value !== null) {
                $params['db_options'][PDO::ATTR_EMULATE_PREPARES] = (bool)$value;
            }
        }

        return $params;
    }

    /**
     * @param array<string,mixed> $httpCfg
     */
    private function resolveHttpTransport(array $httpCfg): HttpTransportInterface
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
            return new NativeHttpTransport();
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

    /**
     * @param list<string> $hostAllowlist
     */
    private function validateHttpEndpoint(
        string $clientName,
        string $endpointName,
        string $uri,
        bool $allowPrivateNetwork,
        bool $strictDnsResolution,
        array $hostAllowlist
    ): void {
        $parts = parse_url($uri);
        $safeUri = $this->redactUriForExceptionMessage($uri, is_array($parts) ? $parts : null);
        if (!is_array($parts)) {
            throw new \RuntimeException("Http client '{$clientName}' {$endpointName} is invalid URI: {$safeUri}");
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \RuntimeException("Http client '{$clientName}' {$endpointName} must be absolute http(s) URI: {$safeUri}");
        }
        if (!$this->isValidHost($host)) {
            $safeHost = $this->sanitizeOneLine($host);
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$safeHost}' is invalid"
            );
        }

        if ($hostAllowlist !== [] && !in_array($host, $hostAllowlist, true)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$host}' is not in host_allowlist"
            );
        }

        if ($allowPrivateNetwork) {
            return;
        }

        if ($this->isLoopbackHost($host) || $this->isPrivateOrReservedIpHost($host)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} points to private/reserved IP '{$host}'. " .
                "Set allow_private_network=true explicitly if this is intended."
            );
        }

        $resolvedIps = $this->resolveHostIps($host);
        if ($strictDnsResolution && filter_var($host, FILTER_VALIDATE_IP) === false && $resolvedIps === []) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$host}' could not be resolved under strict_dns_resolution"
            );
        }

        foreach ($resolvedIps as $resolvedIp) {
            if ($this->isLoopbackHost($resolvedIp) || $this->isPrivateOrReservedIpHost($resolvedIp)) {
                throw new \RuntimeException(
                    "Http client '{$clientName}' {$endpointName} host '{$host}' resolves to private/reserved IP '{$resolvedIp}'. " .
                    "Set allow_private_network=true explicitly if this is intended."
                );
            }
        }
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

    /**
     * Redacts URIs for exception messages to avoid leaking secrets via query/userinfo and to prevent log injection.
     *
     * @param array<string,mixed>|null $parts
     */
    private function redactUriForExceptionMessage(string $uri, ?array $parts = null): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '<empty>';
        }

        if ($parts === null) {
            $parsed = parse_url($uri);
            $parts = is_array($parsed) ? $parsed : null;
        }

        if ($parts !== null) {
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            $host = strtolower((string)($parts['host'] ?? ''));
            $port = $parts['port'] ?? null;
            $path = (string)($parts['path'] ?? '');

            $safe = '';
            if ($scheme !== '') {
                $safe .= $scheme . '://';
            }
            if ($host !== '') {
                $safe .= $host;
            }
            if (is_int($port) && $port > 0) {
                $safe .= ':' . $port;
            }
            if ($path !== '') {
                $safe .= $path;
            }
            if ($safe !== '') {
                return $this->sanitizeOneLine($safe);
            }
        }

        // Fallback: strip query/fragment and redact userinfo for best-effort safety.
        $base = (string)(preg_split('/[?#]/', $uri, 2)[0] ?? $uri);
        $base = preg_replace('#//[^/]*@#', '//<redacted>@', $base) ?? $base;
        return $this->sanitizeOneLine($base);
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

    private function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost' || $host === '::1') {
            return true;
        }
        return preg_match('/^127(?:\.\d{1,3}){3}$/', $host) === 1;
    }

    private function isPrivateOrReservedIpHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($this->isLoopbackHost($host)) {
            return false;
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [strtolower($host)];
        }

        $numericIpv4 = $this->resolveNonCanonicalIpv4Host($host);
        if ($numericIpv4 !== null) {
            return [$numericIpv4];
        }

        $resolved = [];
        if ($this->dnsResolver !== null) {
            $resolved = (array)($this->dnsResolver)($host);
            return $this->normalizeResolvedIps($resolved);
        }

        $aRecords = gethostbynamel($host);
        if (is_array($aRecords)) {
            $resolved = [...$resolved, ...$aRecords];
        }

        if (function_exists('dns_get_record')) {
            $dnsA = @dns_get_record($host, DNS_A);
            if (is_array($dnsA)) {
                foreach ($dnsA as $record) {
                    $ip = $record['ip'] ?? null;
                    if (is_string($ip) && $ip !== '') {
                        $resolved[] = $ip;
                    }
                }
            }

            $dnsAaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($dnsAaaa)) {
                foreach ($dnsAaaa as $record) {
                    $ipv6 = $record['ipv6'] ?? null;
                    if (is_string($ipv6) && $ipv6 !== '') {
                        $resolved[] = $ipv6;
                    }
                }
            }
        }

        return $this->normalizeResolvedIps($resolved);
    }

    private function resolveNonCanonicalIpv4Host(string $host): ?string
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if (preg_match('/^[0-9a-fx.]+$/', $host) !== 1) {
            return null;
        }

        $parts = explode('.', $host);
        $count = count($parts);
        if ($count > 4) {
            return null;
        }

        $values = [];
        foreach ($parts as $part) {
            $value = $this->parseIpv4NumericPart($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        $ipLong = null;
        if ($count === 1) {
            $ipLong = $values[0];
        } elseif ($count === 2) {
            if ($values[0] > 0xFF || $values[1] > 0xFFFFFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | $values[1];
        } elseif ($count === 3) {
            if ($values[0] > 0xFF || $values[1] > 0xFF || $values[2] > 0xFFFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | ($values[1] << 16) | $values[2];
        } else {
            if ($values[0] > 0xFF || $values[1] > 0xFF || $values[2] > 0xFF || $values[3] > 0xFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | ($values[1] << 16) | ($values[2] << 8) | $values[3];
        }

        $a = (int)(($ipLong >> 24) & 0xFF);
        $b = (int)(($ipLong >> 16) & 0xFF);
        $c = (int)(($ipLong >> 8) & 0xFF);
        $d = (int)($ipLong & 0xFF);
        return "{$a}.{$b}.{$c}.{$d}";
    }

    private function parseIpv4NumericPart(string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }

        $base = 10;
        $digits = $raw;
        if (str_starts_with($raw, '0x')) {
            $base = 16;
            $digits = substr($raw, 2);
            if ($digits === '' || preg_match('/^[0-9a-f]+$/', $digits) !== 1) {
                return null;
            }
        } elseif (strlen($raw) > 1 && $raw[0] === '0') {
            $base = 8;
            $digits = substr($raw, 1);
            if ($digits === '' || preg_match('/^[0-7]+$/', $digits) !== 1) {
                return null;
            }
        } else {
            if (preg_match('/^[0-9]+$/', $raw) !== 1) {
                return null;
            }
        }

        $value = 0;
        $len = strlen($digits);
        for ($i = 0; $i < $len; $i++) {
            $char = $digits[$i];
            if ($char >= '0' && $char <= '9') {
                $digit = ord($char) - ord('0');
            } else {
                $digit = ord($char) - ord('a') + 10;
            }
            if ($digit < 0 || $digit >= $base) {
                return null;
            }
            if ($value > intdiv((0xFFFFFFFF - $digit), $base)) {
                return null;
            }
            $value = ($value * $base) + $digit;
        }

        return $value;
    }

    /**
     * @param list<string> $ips
     * @return list<string>
     */
    private function normalizeResolvedIps(array $ips): array
    {
        $out = [];
        foreach ($ips as $ip) {
            $normalized = strtolower(trim((string)$ip));
            if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $out[$normalized] = true;
        }
        return array_keys($out);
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

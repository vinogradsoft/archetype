<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Configure the transport and apply the same endpoint policy to OAuth and data requests. */
final readonly class HttpClientFactory
{
    public const string KEY = 'http';
    private HttpSecurityValidator $securityValidator;

    public function __construct(private ?object $sharedHttp = null, ?callable $dnsResolver = null)
    {
        $this->securityValidator = new HttpSecurityValidator($dnsResolver);
    }

    /** @param array<string, mixed> $httpCfg */
    public function create(string $name, array $httpCfg): HttpClient
    {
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
        $validator = $this->securityValidator;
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

        $transport = $this->resolveHttpTransport($httpCfg, $resolveProvider);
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
}

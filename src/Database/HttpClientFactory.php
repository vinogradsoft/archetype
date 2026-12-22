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
        $name = ExceptionMessageSanitizer::sanitizeOneLine($name);
        $baseUri = rtrim(HttpSecurityValidator::requiredString($httpCfg['base_uri'] ?? null, 'base_uri', $name), '/');
        if ($baseUri === '') {
            throw new \RuntimeException("Http client '{$name}' misconfigured: base_uri is required");
        }
        $allowPrivateNetwork = HttpSecurityValidator::flag($httpCfg['allow_private_network'] ?? null, 'allow_private_network', $name);
        $strictDnsResolution = HttpSecurityValidator::strictDnsResolution($httpCfg, $name);
        $hostAllowlist = HttpSecurityValidator::normalizeHostAllowlist($httpCfg['host_allowlist'] ?? [], $name);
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
        $headers = HttpHeaders::normalize($httpCfg['headers'] ?? [], "Http client '{$name}'");
        $logger = $httpCfg['logger'] ?? null;
        if ($logger !== null && !is_callable($logger)) {
            throw new \RuntimeException("Invalid HTTP logger for '{$name}': expected callable.");
        }

        $tokenProvider = null;
        if (isset($httpCfg['oauth'])) {
            $oauth = HttpSecurityValidator::oauth($httpCfg['oauth'], $name);
            $tokenUrl = HttpSecurityValidator::requiredString($oauth['token_url'] ?? null, 'oauth.token_url', $name);
            $clientId = HttpSecurityValidator::requiredString($oauth['client_id'] ?? null, 'oauth.client_id', $name);
            $clientSecret = HttpSecurityValidator::requiredString($oauth['client_secret'] ?? null, 'oauth.client_secret', $name);
            $extraForm = HttpSecurityValidator::oauthExtraForm($oauth, $name);
            $validateEndpoint('oauth.token_url', $tokenUrl);
            $includeErrorBodyInException = HttpSecurityValidator::flag(
                $oauth['include_error_body_in_exception'] ?? null, 'oauth.include_error_body_in_exception', $name,
            );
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
}

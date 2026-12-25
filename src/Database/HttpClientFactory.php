<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Configure the transport and apply the same endpoint policy to OAuth and data requests. */
final readonly class HttpClientFactory
{
    public const string KEY = 'http';
    /** @var null|\Closure(string):array<int,string> */
    private ?\Closure $dnsResolver;

    public function __construct(private ?HttpTransportInterface $sharedHttp = null, ?callable $dnsResolver = null)
    {
        $this->dnsResolver = $dnsResolver === null ? null : \Closure::fromCallable($dnsResolver);
    }

    /** @param array<string, mixed> $httpCfg */
    public function create(string $name, array $httpCfg): HttpClient
    {
        $name = ExceptionMessageSanitizer::sanitizeOneLine($name);
        $baseUri = rtrim(HttpSecurityValidator::requiredString($httpCfg['base_uri'] ?? null, 'base_uri', $name), '/');
        if ($baseUri === '') {
            throw new \RuntimeException("Http client '{$name}' misconfigured: base_uri is required");
        }
        $limit = self::responseLimit($httpCfg, $name);
        $validator = new HttpSecurityValidator(
            $this->dnsResolver,
            $name,
            HttpSecurityValidator::flag($httpCfg['allow_private_network'] ?? null, 'allow_private_network', $name),
            HttpSecurityValidator::strictDnsResolution($httpCfg, $name),
            HttpSecurityValidator::normalizeHostAllowlist($httpCfg['host_allowlist'] ?? [], $name),
        );
        $validator->validateHttpEndpoint('base_uri', $baseUri);
        $transport = self::transport($httpCfg, $validator->requiresPinning(), $name, $this->sharedHttp);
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
            $validator->validateHttpEndpoint('oauth.token_url', $tokenUrl);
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
                endpointValidator: $validator,
                includeErrorBodyInException: $includeErrorBodyInException,
                maxResponseBytes: $limit,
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
            $validator,
            $limit,
        );
    }

    /** @param array<string,mixed> $httpCfg */
    public static function responseLimit(array $httpCfg, string $name = 'default'): int
    {
        return array_key_exists('max_response_bytes', $httpCfg)
            ? HttpTransportResponse::requireLimit($httpCfg['max_response_bytes'], $name)
            : HttpTransportResponse::DEFAULT_MAX_BYTES;
    }

    /** @param array<string,mixed> $httpCfg */
    public static function transport(
        array $httpCfg,
        bool $requirePinning,
        string $name = 'default',
        ?HttpTransportInterface $sharedHttp = null,
    ): HttpTransportInterface {
        if (isset($httpCfg['http_client'])) {
            throw InvalidHttpInput::option($name, 'http_client cannot enforce response limits. Use transport implementing HttpTransportInterface.');
        }
        $transport = $httpCfg['transport'] ?? $sharedHttp;
        if ($transport === null) {
            return new NativeHttpTransport();
        }
        if (!$transport instanceof HttpTransportInterface) {
            throw InvalidHttpInput::option($name, 'transport must implement HttpTransportInterface');
        }
        if ($requirePinning) {
            try {
                $supported = $transport->supportsIpPinning();
            } catch (\Throwable) {
                throw InvalidHttpInput::option($name, 'transport could not confirm required IP pinning');
            }
            if (!$supported) {
                throw InvalidHttpInput::option($name, 'transport does not support required IP pinning');
            }
        }
        return $transport;
    }
}

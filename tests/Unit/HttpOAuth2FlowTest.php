<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use Archetype\Database\HttpClient;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\ObjectHttpTransportBridge;
use Archetype\Database\SimpleHttpAccess;
use PHPUnit\Framework\TestCase;

final class QueueHttpTransport implements HttpTransportInterface
{
    /** @var array<int,array<string,mixed>> */
    public array $calls = [];

    /** @var array<int,HttpTransportResponse|\Throwable> */
    private array $queue;

    /**
     * @param array<int,HttpTransportResponse|\Throwable> $queue
     */
    public function __construct(array $queue)
    {
        $this->queue = $queue;
    }

    #[\Override]
    public function supportsIpPinning(): bool
    {
        return true;
    }

    #[\Override]
    public function postJson(string $uri, array $headers, string $jsonBody, float $timeoutSeconds, ?array $pinnedIps = null): HttpTransportResponse
    {
        $this->calls[] = [
            'kind' => 'json',
            'uri' => $uri,
            'headers' => $headers,
            'body' => $jsonBody,
            'timeout' => $timeoutSeconds,
            'pinnedIps' => $pinnedIps,
        ];
        return $this->shift();
    }

    #[\Override]
    public function postForm(string $uri, array $headers, array $formParams, float $timeoutSeconds, ?array $pinnedIps = null): HttpTransportResponse
    {
        $this->calls[] = [
            'kind' => 'form',
            'uri' => $uri,
            'headers' => $headers,
            'form' => $formParams,
            'timeout' => $timeoutSeconds,
            'pinnedIps' => $pinnedIps,
        ];
        return $this->shift();
    }

    private function shift(): HttpTransportResponse
    {
        if ($this->queue === []) {
            throw new \RuntimeException('No queued HTTP response');
        }

        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }
}

final class LegacyHttpResponse
{
    public function __construct(
        private readonly int $statusCode,
        private readonly string $body
    ) {}

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}

final class LegacyCaptureHttpClient
{
    /** @var list<array{uri:string,options:array<string,mixed>}> */
    public array $calls = [];

    public function __construct(
        private readonly LegacyHttpResponse $response
    ) {}

    /**
     * @param array<string,mixed> $options
     */
    public function post(string $uri, array $options): LegacyHttpResponse
    {
        $this->calls[] = ['uri' => $uri, 'options' => $options];
        return $this->response;
    }
}

/** @group security */
final class HttpOAuth2FlowTest extends TestCase
{
    private static function registry(?QueueHttpTransport $transport = null): ClientRegistry
    {
        return new ClientRegistry($transport ?? new QueueHttpTransport([]), static fn(): array => ['93.184.216.34']);
    }

    public function testClientCredentialsTokenIsFetchedAndUsedForSelect(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"access_token":"token-v1","expires_in":3600}'),
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
                'extra_form' => ['scope' => 'profiles.read', 'audience' => 'profiles'],
            ],
        ]);

        $client = $registry->get('profiles');
        $rows = $client->select('SELECT * FROM profiles WHERE id = :id', ['id' => 1]);

        self::assertSame([['id' => 1]], $rows);
        self::assertCount(2, $transport->calls);

        $tokenReq = $transport->calls[0];
        self::assertSame('form', $tokenReq['kind']);
        self::assertSame(['93.184.216.34'], $tokenReq['pinnedIps']);
        self::assertSame('https://auth.example.test/oauth/token', $tokenReq['uri']);
        self::assertSame('client_credentials', $tokenReq['form']['grant_type'] ?? null);
        self::assertSame('cid', $tokenReq['form']['client_id'] ?? null);
        self::assertSame('csecret', $tokenReq['form']['client_secret'] ?? null);
        self::assertSame('profiles.read', $tokenReq['form']['scope'] ?? null);
        self::assertSame('profiles', $tokenReq['form']['audience'] ?? null);

        $selectReq = $transport->calls[1];
        self::assertSame('json', $selectReq['kind']);
        self::assertSame(['93.184.216.34'], $selectReq['pinnedIps']);
        self::assertSame('https://api.example.test/select', $selectReq['uri']);
        self::assertSame('Bearer token-v1', $selectReq['headers']['Authorization'] ?? null);
    }

    public function testTokenRefreshOnUnauthorizedAndRetrySelect(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"access_token":"token-v1","expires_in":3600}'),
            new HttpTransportResponse(401, '{"error":"unauthorized"}'),
            new HttpTransportResponse(200, '{"access_token":"token-v2","expires_in":3600}'),
            new HttpTransportResponse(200, '{"rows":[{"id":2}]}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        $client = $registry->get('profiles');
        $rows = $client->select('SELECT * FROM profiles WHERE id = :id', ['id' => 2]);

        self::assertSame([['id' => 2]], $rows);
        self::assertCount(4, $transport->calls);

        $firstSelect = $transport->calls[1];
        $secondSelect = $transport->calls[3];
        self::assertSame('Bearer token-v1', $firstSelect['headers']['Authorization'] ?? null);
        self::assertSame('Bearer token-v2', $secondSelect['headers']['Authorization'] ?? null);
        self::assertSame('https://api.example.test/select', $secondSelect['uri']);
    }

    public function testUnauthorizedWithoutProviderDoesNotRepeatTheRequest(): void
    {
        $transport = new QueueHttpTransport([new HttpTransportResponse(401, '{}')]);
        $registry = self::registry($transport);
        $registry->registerHttp('profiles', ['base_uri' => 'https://api.example.test']);

        self::assertSame([], $registry->get('profiles')->select('SELECT 1'));
        self::assertSame(['json'], array_column($transport->calls, 'kind'));
    }

    public function testRepeatedUnauthorizedRefreshesOnlyOnceForTheAttempt(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"access_token":"token-v1","expires_in":3600}'),
            new HttpTransportResponse(401, '{}'),
            new HttpTransportResponse(200, '{"access_token":"token-v2","expires_in":3600}'),
            new HttpTransportResponse(401, '{}'),
        ]);
        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        self::assertSame([], $registry->get('profiles')->select('SELECT 1'));
        self::assertSame(['form', 'json', 'form', 'json'], array_column($transport->calls, 'kind'));
    }

    public function testOauthTokenEndpointErrorDoesNotLeakResponseBodyInExceptionMessage(): void
    {
        $marker = 'supersecret-marker';
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(400, '{"error":"invalid_client","error_description":"' . $marker . '"}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for OAuth2 token HTTP error.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('OAuth2 token request failed with HTTP 400', $e->getMessage());
            self::assertStringContainsString('invalid_client', $e->getMessage());
            self::assertStringNotContainsString($marker, $e->getMessage());
        }
    }

    public function testOauthTokenErrorCodeIsSanitizedAndRedactedInExceptionMessage(): void
    {
        $secret = 'very-secret-value';
        $token = 'token-raw-value';
        $camelSecret = 'camel-secret-value';
        $camelToken = 'camel-token-value';
        $idToken = 'id-token-value';
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(
                400,
                '{"error":"invalid_client\\nclient_secret=' . $secret . '&access_token=' . $token . '&clientSecret=' . $camelSecret . '&accessToken=' . $camelToken . '&idToken=' . $idToken . '"}'
            ),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for OAuth2 token HTTP error.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('OAuth2 token request failed with HTTP 400', $e->getMessage());
            self::assertStringContainsString('error=invalid_client', $e->getMessage());
            self::assertStringContainsString('\\n', $e->getMessage());
            self::assertStringContainsString('<redacted>', $e->getMessage());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
            self::assertStringNotContainsString($camelSecret, $e->getMessage());
            self::assertStringNotContainsString($camelToken, $e->getMessage());
            self::assertStringNotContainsString($idToken, $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testOauthTokenEndpointErrorBodyCanBeIncludedExplicitlyForDebug(): void
    {
        $marker = 'supersecret-marker';
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(400, '{"error":"invalid_client","error_description":"' . $marker . '"}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
                'include_error_body_in_exception' => true,
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for OAuth2 token HTTP error.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('OAuth2 token request failed with HTTP 400', $e->getMessage());
            self::assertStringContainsString('invalid_client', $e->getMessage());
            self::assertStringContainsString($marker, $e->getMessage());
        }
    }

    public function testOauthTokenEndpointIncludedErrorBodyRedactsSensitiveFields(): void
    {
        $secret = 'client-secret-raw';
        $accessToken = 'token-raw-abc';
        $refreshToken = 'refresh-raw-xyz';
        $camelSecret = 'camel-secret-raw';
        $camelAccessToken = 'camel-token-raw-abc';
        $camelRefreshToken = 'camel-refresh-raw-xyz';
        $idToken = 'id-token-raw-abc';
        $camelIdToken = 'camel-id-token-raw-abc';
        $password = 'pw-raw-123';
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(
                400,
                '{"error":"invalid_client","client_secret":"' . $secret . '","access_token":"' . $accessToken . '","refresh_token":"' . $refreshToken . '","clientSecret":"' . $camelSecret . '","accessToken":"' . $camelAccessToken . '","refreshToken":"' . $camelRefreshToken . '","id_token":"' . $idToken . '","idToken":"' . $camelIdToken . '","password":"' . $password . '"}'
            ),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
                'include_error_body_in_exception' => true,
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for OAuth2 token HTTP error.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('OAuth2 token request failed with HTTP 400', $e->getMessage());
            self::assertStringContainsString('invalid_client', $e->getMessage());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($accessToken, $e->getMessage());
            self::assertStringNotContainsString($refreshToken, $e->getMessage());
            self::assertStringNotContainsString($camelSecret, $e->getMessage());
            self::assertStringNotContainsString($camelAccessToken, $e->getMessage());
            self::assertStringNotContainsString($camelRefreshToken, $e->getMessage());
            self::assertStringNotContainsString($idToken, $e->getMessage());
            self::assertStringNotContainsString($camelIdToken, $e->getMessage());
            self::assertStringNotContainsString($password, $e->getMessage());
            self::assertStringContainsString('client_secret', $e->getMessage());
            self::assertStringContainsString('access_token', $e->getMessage());
            self::assertStringContainsString('refresh_token', $e->getMessage());
            self::assertStringContainsString('clientSecret', $e->getMessage());
            self::assertStringContainsString('accessToken', $e->getMessage());
            self::assertStringContainsString('refreshToken', $e->getMessage());
            self::assertStringContainsString('id_token', $e->getMessage());
            self::assertStringContainsString('idToken', $e->getMessage());
            self::assertStringContainsString('password', $e->getMessage());
            self::assertStringContainsString('<redacted>', $e->getMessage());
        }
    }

    public function testOauthTokenTransportExceptionDoesNotLeakSecretsInExceptionMessage(): void
    {
        $secret = 'csecret-123';
        $token = 'token-abc.def.ghi';
        $tokenUrl = "https://auth.example.test/oauth/token?client_secret={$secret}&access_token={$token}";

        $transport = new QueueHttpTransport([
            new \RuntimeException("connect failed: {$tokenUrl} (Authorization: Bearer {$token})"),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => $tokenUrl,
                'client_id' => 'cid',
                'client_secret' => $secret,
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for OAuth2 token transport error.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('OAuth2 token request failed:', $e->getMessage());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
            self::assertStringNotContainsString($tokenUrl, $e->getMessage());
            self::assertStringContainsString('https://auth.example.test/oauth/token', $e->getMessage());
            self::assertStringContainsString('<redacted>', $e->getMessage());
        }
    }

    public function testOauthAccessTokenWithCrLfIsRejectedToPreventHeaderInjection(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, "{\"access_token\":\"token\\r\\nInjected: true\",\"expires_in\":3600}"),
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        $client = $registry->get('profiles');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OAuth2 access_token contains forbidden characters');

        try {
            $client->select('SELECT 1');
        } finally {
            self::assertCount(1, $transport->calls, 'Select request must not be sent when token is unsafe.');
        }
    }

    public function testDefaultHeaderValueWithCrLfIsRejectedBeforeRequest(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);

        $registry = self::registry($transport);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'headers' => [
                'X-Test' => "ok\r\nInjected: true",
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("value contains forbidden characters");
        $registry->get('profiles');
    }

    public function testHeadersMustBeArrayWhenProvided(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'headers' => 'X-Test: ok',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' headers must be array when provided"
        );
        $registry->get('profiles');
    }

    public function testHeaderNameMustBeValidAtClientBootstrap(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'headers' => [
                'Bad Header' => 'ok',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' header name 'Bad Header' contains invalid characters"
        );
        $registry->get('profiles');
    }

    public function testHeaderNameRejectsLeadingOrTrailingWhitespaceAtClientBootstrap(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'headers' => [
                ' X-Test' => 'ok',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' header name must not contain leading/trailing whitespace"
        );
        $registry->get('profiles');
    }

    public function testHeaderValueMustBeScalarAtClientBootstrap(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'headers' => [
                'X-Test' => ['nested' => 'nope'],
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' header 'X-Test' value must be scalar"
        );
        $registry->get('profiles');
    }

    public function testPrivateIpBaseUriIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://10.20.30.40',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("base_uri points to private/reserved IP");
        $registry->get('private-api');
    }

    public function testPrivateIpCanBeEnabledExplicitly(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"rows":[{"id":10}]}'),
        ]);
        $registry = self::registry($transport);
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://10.20.30.40',
            'allow_private_network' => true,
        ]);

        $rows = $registry->get('private-api')->select('SELECT 1');
        self::assertSame([['id' => 10]], $rows);
        self::assertSame('http://10.20.30.40/select', $transport->calls[0]['uri'] ?? null);
    }

    public static function loopbackHosts(): iterable
    {
        yield ['localhost'];
        yield ['127.0.0.1'];
        yield ['127.000.000.001'];
    }

    /** @dataProvider loopbackHosts */
    public function testLoopbackBaseUriIsRejectedByDefault(string $host): void
    {
        $registry = new ClientRegistry(dnsResolver: static fn() => self::fail('Unexpected DNS lookup'));
        $registry->registerHttp('loopback-api', [
            'base_uri' => 'http://' . $host,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("base_uri points to private/reserved IP '{$host}'");
        $registry->get('loopback-api');
    }

    public function testDnsResolvedPrivateBaseUriIsRejectedByDefault(): void
    {
        $resolver = static fn(string $host): array => $host === 'api.example.test' ? ['127.0.0.1'] : [];
        $registry = new ClientRegistry(new QueueHttpTransport([]), $resolver);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP '127.0.0.1'");
        $registry->get('profiles');
    }

    public function testNumericEncodedPrivateBaseUriIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://169090600',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP");
        $registry->get('private-api');
    }

    public function testHexEncodedPrivateBaseUriIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://0x7f000001',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP");
        $registry->get('private-api');
    }

    public function testDottedHexEncodedPrivateBaseUriIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://0x7f.0x0.0x0.0x1',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP");
        $registry->get('private-api');
    }

    public function testPercentEncodedHostInBaseUriIsRejected(): void
    {
        $registry = self::registry();
        $registry->registerHttp('private-api', [
            'base_uri' => 'http://%31%32%37.0.0.1',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("base_uri host '%31%32%37.0.0.1' is invalid");
        $registry->get('private-api');
    }

    public function testStrictDnsResolutionRejectsUnresolvedBaseUriHost(): void
    {
        $resolver = static fn(string $host): array => [];
        $registry = new ClientRegistry(new QueueHttpTransport([]), $resolver);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'strict_dns_resolution' => true,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("base_uri host 'api.example.test' could not be resolved under strict_dns_resolution");
        $registry->get('profiles');
    }

    public function testBaseUriRejectsNonCanonicalWhitespaceShape(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => ' https://api.example.test',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' base_uri must not contain leading/trailing whitespace"
        );
        $registry->get('profiles');
    }

    public function testOauthMustBeArrayWhenProvided(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => 'invalid',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth must be object/array when provided"
        );
        $registry->get('profiles');
    }

    public function testOauthClientIdIsRequired(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth.client_id is required"
        );
        $registry->get('profiles');
    }

    public function testOauthClientSecretRejectsNonCanonicalWhitespaceShape(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => ' secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth.client_secret must not contain leading/trailing whitespace"
        );
        $registry->get('profiles');
    }

    public function testOauthExtraFormMustBeArrayWhenProvided(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
                'extra_form' => 'scope=profiles.read',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth.extra_form must be array when provided"
        );
        $registry->get('profiles');
    }

    public function testStrictDnsResolutionRejectsMalformedBooleanFlag(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'strict_dns_resolution' => 'maybe',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' strict_dns_resolution must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
        $registry->get('profiles');
    }

    public function testAllowPrivateNetworkRejectsMalformedBooleanFlag(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'allow_private_network' => ['unexpected' => true],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' allow_private_network must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
        $registry->get('profiles');
    }

    public function testHostAllowlistRejectsUnexpectedHost(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'host_allowlist' => ['allowed.example.test'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("is not in host_allowlist");
        $registry->get('profiles');
    }

    public function testHostAllowlistRejectsNonCanonicalWhitespaceEntries(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'host_allowlist' => [' api.example.test'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('host_allowlist entries must not contain leading/trailing whitespace');
        $registry->get('profiles');
    }

    public function testHostAllowlistRejectsControlCharacterEntries(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'host_allowlist' => ["api.example\n.test"],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('host_allowlist entry');
        $this->expectExceptionMessage('contains control characters');
        $registry->get('profiles');
    }

    public function testHostAllowlistCsvRejectsNonCanonicalWhitespaceEntries(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'host_allowlist' => 'api.example.test, auth.example.test',
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('host_allowlist entries must not contain leading/trailing whitespace');
        $registry->get('profiles');
    }

    public function testLegacyBridgeDisablesRedirectFollowing(): void
    {
        $legacy = new LegacyCaptureHttpClient(new LegacyHttpResponse(200, '{"rows":[{"id":1}]}'));

        $registry = new ClientRegistry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'http_client' => $legacy,
            'allow_private_network' => true,
        ]);

        $rows = $registry->get('profiles')->select('SELECT 1');
        self::assertSame([['id' => 1]], $rows);
        self::assertCount(1, $legacy->calls);

        $call = $legacy->calls[0];
        self::assertSame('https://api.example.test/select', $call['uri']);
        self::assertSame(false, $call['options']['allow_redirects'] ?? null);
        self::assertSame(false, $call['options']['http_errors'] ?? null);
    }

    public function testLegacyBridgeRejectsNonHttpUriSchemeBeforeClientCall(): void
    {
        $legacy = new LegacyCaptureHttpClient(new LegacyHttpResponse(200, '{"ok":true}'));
        $bridge = new ObjectHttpTransportBridge($legacy);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bridge transport supports only absolute http(s) URIs');

        try {
            $bridge->postJson(
                uri: 'file:///etc/passwd',
                headers: ['Accept' => 'application/json'],
                jsonBody: '{}',
                timeoutSeconds: 1.0
            );
        } finally {
            self::assertCount(0, $legacy->calls);
        }
    }

    public function testLegacyBridgeRejectsUriWithoutSchemeBeforeClientCall(): void
    {
        $legacy = new LegacyCaptureHttpClient(new LegacyHttpResponse(200, '{"ok":true}'));
        $bridge = new ObjectHttpTransportBridge($legacy);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('bridge transport supports only absolute http(s) URIs');

        try {
            $bridge->postJson(
                uri: '/relative/path',
                headers: ['Accept' => 'application/json'],
                jsonBody: '{}',
                timeoutSeconds: 1.0
            );
        } finally {
            self::assertCount(0, $legacy->calls);
        }
    }

    public function testLegacyBridgeRejectsHeaderValueWithCrLfBeforeClientCall(): void
    {
        $legacy = new LegacyCaptureHttpClient(new LegacyHttpResponse(200, '{"ok":true}'));
        $bridge = new ObjectHttpTransportBridge($legacy);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("HTTP header 'X-Test' value contains forbidden characters.");

        try {
            $bridge->postJson(
                uri: 'https://api.example.test/select',
                headers: ['X-Test' => "ok\r\nInjected: true"],
                jsonBody: '{}',
                timeoutSeconds: 1.0
            );
        } finally {
            self::assertCount(0, $legacy->calls);
        }
    }

    public function testLegacyBridgeRejectsHeaderNameWithLeadingWhitespaceBeforeClientCall(): void
    {
        $legacy = new LegacyCaptureHttpClient(new LegacyHttpResponse(200, '{"ok":true}'));
        $bridge = new ObjectHttpTransportBridge($legacy);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP header name must not contain leading/trailing whitespace.');

        try {
            $bridge->postJson(
                uri: 'https://api.example.test/select',
                headers: [' X-Test' => 'ok'],
                jsonBody: '{}',
                timeoutSeconds: 1.0
            );
        } finally {
            self::assertCount(0, $legacy->calls);
        }
    }

    public function testDirectHttpClientRejectsHeaderNameWithLeadingWhitespaceBeforeTransportCall(): void
    {
        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);
        $client = new HttpClient(
            http: $transport,
            access: new SimpleHttpAccess(
                name: 'profiles',
                baseUri: 'https://api.example.test',
                defaultHeaders: [' X-Test' => 'ok']
            )
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP header name must not contain leading/trailing whitespace.');

        try {
            $client->select('SELECT 1');
        } finally {
            self::assertCount(0, $transport->calls);
        }
    }

    public function testPrivateOauthTokenUrlIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'http://10.10.0.3/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("oauth.token_url points to private/reserved IP");
        $registry->get('profiles');
    }

    public function testNumericEncodedPrivateOauthTokenUrlIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'http://3232235777/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP");
        $registry->get('profiles');
    }

    public function testHexEncodedPrivateOauthTokenUrlIsRejectedByDefault(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'http://0x7f000001/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP");
        $registry->get('profiles');
    }

    public function testPercentEncodedHostInOauthTokenUrlIsRejected(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'http://%31%32%37.0.0.1/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("oauth.token_url host '%31%32%37.0.0.1' is invalid");
        $registry->get('profiles');
    }

    public function testStrictDnsResolutionRejectsUnresolvedOauthTokenUrlHost(): void
    {
        $resolver = static fn(string $host): array => $host === 'api.example.test' ? ['1.1.1.1'] : [];
        $registry = new ClientRegistry(new QueueHttpTransport([]), $resolver);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'strict_dns_resolution' => true,
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("oauth.token_url host 'auth.example.test' could not be resolved under strict_dns_resolution");
        $registry->get('profiles');
    }

    public function testOauthIncludeErrorBodyRejectsMalformedBooleanFlag(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'secret',
                'include_error_body_in_exception' => 'maybe',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth.include_error_body_in_exception must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)"
        );
        $registry->get('profiles');
    }

    public function testOauthTokenUrlRejectsControlCharacterShape(): void
    {
        $registry = self::registry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => "https://auth.example.test/oauth/\ntoken",
                'client_id' => 'cid',
                'client_secret' => 'secret',
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Http client 'profiles' oauth.token_url contains control characters"
        );
        $registry->get('profiles');
    }

    public function testBaseUriIsRevalidatedBeforeRequestToPreventDnsRebinding(): void
    {
        $resolverCalls = 0;
        $resolver = static function (string $host) use (&$resolverCalls): array {
            if ($host !== 'api.example.test') {
                return [];
            }
            $resolverCalls++;
            return $resolverCalls === 1 ? ['1.1.1.1'] : ['127.0.0.1'];
        };

        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);
        $registry = new ClientRegistry($transport, $resolver);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for rebinding to private IP.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(
                "resolves to private/reserved IP '127.0.0.1'",
                $e->getMessage()
            );
        }

        self::assertCount(0, $transport->calls);
    }

    public function testOauthTokenUrlIsRevalidatedBeforeRefreshToPreventDnsRebinding(): void
    {
        $resolverCalls = [
            'api.example.test' => 0,
            'auth.example.test' => 0,
        ];
        $resolver = static function (string $host) use (&$resolverCalls): array {
            if (!array_key_exists($host, $resolverCalls)) {
                return [];
            }

            $resolverCalls[$host]++;
            if ($host === 'auth.example.test') {
                return $resolverCalls[$host] === 1 ? ['1.1.1.1'] : ['127.0.0.1'];
            }
            return ['1.1.1.1'];
        };

        $transport = new QueueHttpTransport([
            new HttpTransportResponse(200, '{"access_token":"token-v1","expires_in":3600}'),
            new HttpTransportResponse(200, '{"rows":[{"id":1}]}'),
        ]);
        $registry = new ClientRegistry($transport, $resolver);
        $registry->registerHttp('profiles', [
            'base_uri' => 'https://api.example.test',
            'oauth' => [
                'token_url' => 'https://auth.example.test/oauth/token',
                'client_id' => 'cid',
                'client_secret' => 'csecret',
            ],
        ]);

        $client = $registry->get('profiles');

        try {
            $client->select('SELECT 1');
            self::fail('Expected runtime exception for token endpoint rebinding to private IP.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString(
                "oauth.token_url host 'auth.example.test' resolves to private/reserved IP '127.0.0.1'",
                $e->getMessage()
            );
        }

        self::assertCount(0, $transport->calls);
    }
}

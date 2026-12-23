<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use Archetype\Database\HttpClientPolicy;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\NativeHttpTransport;
use Archetype\Database\ObjectHttpTransportBridge;
use PHPUnit\Framework\TestCase;

/** @group security */
final class ClientRegistryHttpWiringTest extends TestCase
{
    private const array API = ['base_uri' => 'https://API.example.test:8443/db'];
    private const array OAUTH = [
        'oauth' => [
            'token_url' => 'https://auth.example.test/token',
            'client_id' => 'id',
            'client_secret' => 'synthetic-credential',
        ],
    ];
    private const array PRODUCTION = [
        'host_allowlist' => ['api.example.test', 'auth.example.test'],
        'strict_dns_resolution' => true,
    ] + self::API + self::OAUTH;

    public function testBuiltInTransportValidatesWhenTheRegistryFirstBuildsTheClient(): void
    {
        $calls = [];
        $registry = new ClientRegistry(dnsResolver: static function (string $host) use (&$calls): array {
            $calls[] = $host;
            return ['93.184.216.34'];
        });
        $registry->registerHttp('api', self::PRODUCTION);
        self::assertSame([], $calls);
        self::assertSame($registry->get('api'), $registry->get('api'));
        self::assertSame(['api.example.test', 'auth.example.test'], $calls);
    }

    public static function suppliedTransports(): iterable
    {
        foreach (['transport', 'shared'] as $source) {
            yield $source . ' native' => [$source, true];
            yield $source . ' custom' => [$source, false];
        }
    }

    /** @dataProvider suppliedTransports */
    public function testEachAttemptUsesExactlyItsOwnAddressesForBothEndpoints(string $source, bool $native): void
    {
        $calls = $dns = [];
        $resolver = static function (string $host) use (&$dns): array {
            $dns[] = $host;
            return ['93.184.216.' . count($dns)];
        };
        $transport = $native ? new NativeHttpTransport(
            static function (string $uri, array $options) use (&$calls): array {
                $calls[] = [$uri, $options[CURLOPT_RESOLVE] ?? null, $options[CURLOPT_PROXY] ?? null];
                $response = str_ends_with($uri, '/token')
                    ? RecordingHttpTransport::token()
                    : RecordingHttpTransport::data(count($calls));
                return ['statusCode' => $response->statusCode, 'body' => $response->body];
            }
        ) : new RecordingHttpTransport();
        $registry = new ClientRegistry($source === 'shared' ? $transport : null, $resolver);
        $config = $source === 'transport' ? ['transport' => $transport] : [];
        $registry->registerHttp('api', $config + self::PRODUCTION);
        $client = $registry->get('api');
        self::assertSame([false, null], iterator_to_array($client->selectStream('SELECT v, n', firstColumn: true)));

        $auth = 'auth.example.test';
        $api = 'api.example.test';
        self::assertSame([$api, $auth, $api, $auth, $api, $auth], $dns);
        $expected = [];
        foreach ([4 => $auth, 3 => $api, 6 => $auth, 5 => $api] as $lookup => $host) {
            $uri = $host === $auth ? self::OAUTH['oauth']['token_url'] : self::API['base_uri'] . '/select';
            $port = $host === $auth ? 443 : 8443;
            $ip = '93.184.216.' . $lookup;
            $expected[] = $native ? [$uri, ["{$host}:{$port}:{$ip}"], ''] : [$uri, [$ip]];
        }
        self::assertSame($expected, $native ? $calls : $transport->calls);
    }

    public static function incompatibleTransports(): iterable
    {
        foreach (['transport', 'shared', 'http_client', 'shared object', 'bridge'] as $source) {
            yield $source . ' default' => [$source, self::API];
            yield $source . ' production with OAuth' => [$source, self::PRODUCTION];
            yield $source . ' strict internal' => [$source, ['allow_private_network' => true] + self::PRODUCTION];
        }
    }

    /** @dataProvider incompatibleTransports */
    public function testTransportWithoutPinningIsRejectedAtClientCreation(string $source, array $config): void
    {
        $legacy = new class {
            public int $calls = 0;
            public function post(): never { ++$this->calls; throw new \LogicException('Unexpected call'); }
        };
        $transport = new RecordingHttpTransport(false);
        $shared = match ($source) {
            'shared' => $transport,
            'shared object' => $legacy,
            default => null,
        };
        $config += match ($source) {
            'http_client' => ['http_client' => $legacy],
            'bridge' => ['transport' => new ObjectHttpTransportBridge($legacy)],
            'transport' => ['transport' => $transport],
            default => [],
        };
        $registry = new ClientRegistry($shared, static fn(): array => ['93.184.216.34']);
        $registry->registerHttp('api', $config);
        $this->assertRefused(fn() => $registry->get('api'), 'IP pinning');
        self::assertSame([], $transport->calls);
        self::assertSame(0, $legacy->calls);
        if ($shared === null && isset($config['oauth']) && !isset($config['allow_private_network'])) {
            self::assertStringContainsString('IP pinning', HttpClientPolicy::productionViolation($config));
        }
    }

    public static function failedLookups(): iterable
    {
        foreach ([false, true] as $strict) {
            foreach (['base_uri', 'base_uri with OAuth', 'oauth.token_url'] as $endpoint) {
                foreach (['empty', 'error', 'invalid', 'private'] as $result) {
                    yield [$strict, $endpoint, $result];
                }
            }
        }
    }

    /** @dataProvider failedLookups */
    public function testRefusalAtRequestDoesNotSendOrRetry(bool $strict, string $endpoint, string $result): void
    {
        $calls = [];
        $resolver = static function (string $host) use (&$calls, $endpoint, $result): array {
            $calls[$host] = ($calls[$host] ?? 0) + 1;
            if ($calls[$host] !== 2 || ($endpoint === 'oauth.token_url' && $host === 'api.example.test')) {
                return ['93.184.216.34'];
            }
            return match ($result) {
                'empty' => [],
                'error' => throw new \RuntimeException("synthetic-credential\nAuthorization: Bearer synthetic-token"),
                'invalid' => ['93.184.216.34', 'synthetic-credential'],
                'private' => ['93.184.216.34', '10.0.0.8'],
            };
        };
        $transport = new RecordingHttpTransport();
        $registry = new ClientRegistry($transport, $resolver);
        $config = ['strict_dns_resolution' => $strict, 'headers' => ['Authorization' => 'Bearer synthetic-token']];
        $registry->registerHttp('api', $config + ($endpoint === 'base_uri' ? self::API : self::PRODUCTION));
        $client = $registry->get('api');
        $this->assertRefused(fn() => $client->select('SELECT 1'), $endpoint === 'oauth.token_url' ? $endpoint : 'base_uri');
        self::assertSame([], $transport->calls);
        self::assertSame(2, $calls[$endpoint === 'oauth.token_url' ? 'auth.example.test' : 'api.example.test']);
    }

    public function testNonStrictLookupCanBeDeferredButMustSucceedBeforeSending(): void
    {
        foreach ([[], ['host_allowlist' => ['api.example.test']]] as $options) {
            $answers = [[], [], ['93.184.216.34']];
            $resolver = static function () use (&$answers): array { return array_shift($answers); };
            $calls = [];
            $transport = new NativeHttpTransport(static function (string $uri, array $options) use (&$calls): array {
                $calls[] = $options[CURLOPT_RESOLVE] ?? null;
                return ['statusCode' => 200, 'body' => '[]'];
            });
            $registry = new ClientRegistry($transport, $resolver);
            $registry->registerHttp('api', self::API + $options);
            $client = $registry->get('api');
            $this->assertRefused(fn() => $client->select('SELECT 1'), 'could not be resolved');
            self::assertSame([], $calls);
            self::assertSame([], $client->select('SELECT 2'));
            self::assertSame([['api.example.test:8443:93.184.216.34']], $calls);
            self::assertSame([], $answers);
        }
    }

    public function testAnExplicitResolverErrorIsNotAnEmptyNonStrictAnswer(): void
    {
        $transport = new RecordingHttpTransport();
        $registry = new ClientRegistry($transport, static fn() => throw new \RuntimeException('synthetic-credential'));
        $registry->registerHttp('api', self::API);
        $this->assertRefused(fn() => $registry->get('api'), 'base_uri');
        self::assertSame([], $transport->calls);
    }

    public function testCapabilityErrorsAreSafeForBothPolicyAndFactory(): void
    {
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->method('supportsIpPinning')->willThrowException(new \RuntimeException("synthetic-credential\nsynthetic-token"));
        $transport->expects(self::never())->method('postJson');
        $transport->expects(self::never())->method('postForm');
        $options = ['transport' => $transport] + self::PRODUCTION;
        $this->assertRefused(fn() => HttpClientPolicy::assertProductionSafe($options), 'IP pinning');
        $registry = new ClientRegistry(dnsResolver: static fn(): array => ['93.184.216.34']);
        $registry->registerHttp('api', $options);
        $this->assertRefused(fn() => $registry->get('api'), 'IP pinning');
    }

    public function testServerRetryDoesNotReuseAnEarlierAnswer(): void
    {
        $dns = 0;
        $resolver = static function () use (&$dns): array {
            return ['93.184.216.' . ++$dns];
        };
        $calls = [];
        $transport = new NativeHttpTransport(static function (string $uri, array $options) use (&$calls): array {
            $calls[] = $options[CURLOPT_RESOLVE] ?? null;
            return ['statusCode' => count($calls) === 1 ? 503 : 200, 'body' => '{"rows":[{"wind":1}]}'];
        });
        $registry = new ClientRegistry($transport, $resolver);
        $registry->registerHttp('api', self::API);
        self::assertSame([['wind' => 1]], $registry->get('api')->select('SELECT wind'));
        self::assertSame([['api.example.test:8443:93.184.216.2'], ['api.example.test:8443:93.184.216.3']], $calls);
        self::assertSame(3, $dns);
    }

    public function testRefusalOnRefreshStopsFurtherRequests(): void
    {
        foreach (['auth.example.test', 'api.example.test'] as $blocked) {
            $lookups = 0;
            $resolver = static function (string $host) use ($blocked, &$lookups): array {
                return $host === $blocked && ++$lookups === 3 ? [] : ['93.184.216.34'];
            };
            $transport = new RecordingHttpTransport();
            $registry = new ClientRegistry($transport, $resolver);
            $registry->registerHttp('api', self::PRODUCTION);
            $endpoint = $blocked === 'auth.example.test' ? 'oauth.token_url' : 'base_uri';
            $this->assertRefused(fn() => $registry->get('api')->select('SELECT 1'), $endpoint);
            self::assertSame(3, $lookups);
            self::assertCount(2, $transport->calls);
        }
    }

    public function testStrictInternalClientStillRequiresResolutionAndPinsPrivateAddresses(): void
    {
        $config = ['allow_private_network' => true, 'strict_dns_resolution' => true] + self::API;
        $transport = new RecordingHttpTransport();
        $unresolved = new ClientRegistry($transport, static fn(): array => []);
        $unresolved->registerHttp('api', $config);
        $this->assertRefused(fn() => $unresolved->get('api'), 'strict_dns_resolution');
        self::assertSame([], $transport->calls);

        $registry = new ClientRegistry($transport, static fn(): array => ['10.0.0.8']);
        $registry->registerHttp('api', $config);
        self::assertSame([['v' => false, 'n' => 1], ['v' => null, 'n' => 2]], $registry->get('api')->select('SELECT 1'));
        self::assertSame([[self::API['base_uri'] . '/select', ['10.0.0.8']]], $transport->calls);
    }

    public function testStrictInternalOAuthCannotFallBackToIndependentResolution(): void
    {
        $transport = new RecordingHttpTransport();
        $answers = [['10.0.0.1'], ['10.0.0.2'], ['10.0.0.1'], []];
        $registry = new ClientRegistry($transport, static function () use (&$answers): array {
            return array_shift($answers);
        });
        $registry->registerHttp('api', ['allow_private_network' => true] + self::PRODUCTION);
        $client = $registry->get('api');
        $this->assertRefused(fn() => $client->select('SELECT 1'), 'oauth.token_url');
        self::assertSame([], $answers);
        self::assertSame([], $transport->calls);
    }

    public function testDelegatedResolutionStillChecksBothHostNames(): void
    {
        $transport = new RecordingHttpTransport(false);
        $registry = new ClientRegistry($transport, static fn() => self::fail('Resolution was delegated'));
        $config = ['allow_private_network' => true, 'strict_dns_resolution' => false];
        foreach ([['auth.example.test'], ['api.example.test']] as $index => $list) {
            $registry->registerHttp("invalid{$index}", $config + ['host_allowlist' => $list] + self::PRODUCTION);
            $this->assertRefused(fn() => $registry->get("invalid{$index}"), 'host_allowlist');
        }
        self::assertSame([], $transport->calls);
        $registry->registerHttp('api', $config + self::PRODUCTION);
        $registry->get('api')->select('SELECT 1');
        self::assertSame([null, null, null, null], array_column($transport->calls, 1));
    }

    public function testSharedAndExplicitBridgesCanDelegateBothRequests(): void
    {
        foreach (['shared', 'http_client', 'transport'] as $source) {
            $legacy = new class {
                public array $calls = [];

                public function post(string $uri, array $options): self
                {
                    $this->calls[] = [$uri, $options];
                    return $this;
                }

                public function getStatusCode(): int { return 200; }

                public function getBody(): string
                {
                    return count($this->calls) === 1
                        ? '{"access_token":"test-token","expires_in":3600}'
                        : '{"rows":[{"wind":7}]}';
                }
            };
            $registry = new ClientRegistry(
                $source === 'shared' ? $legacy : null,
                static fn() => self::fail('Resolution was delegated'),
            );
            $options = match ($source) {
                'http_client' => ['http_client' => $legacy],
                'transport' => ['transport' => new ObjectHttpTransportBridge($legacy)],
                default => [],
            };
            $registry->registerHttp('api', $options + ['allow_private_network' => true, 'strict_dns_resolution' => false] + self::PRODUCTION);
            self::assertSame([['wind' => 7]], $registry->get('api')->select('SELECT wind'));
            self::assertSame([self::OAUTH['oauth']['token_url'], self::API['base_uri'] . '/select'], array_column($legacy->calls, 0));
            self::assertSame('client_credentials', $legacy->calls[0][1]['form_params']['grant_type']);
            self::assertSame('Bearer test-token', $legacy->calls[1][1]['headers']['Authorization']);
            foreach ($legacy->calls as [, $request]) {
                self::assertFalse($request['allow_redirects']);
                self::assertFalse($request['http_errors']);
            }
        }
    }

    public function testExplicitTransportOverridesARegistryBridgeWithoutWeakeningThePolicy(): void
    {
        $legacy = new class {
            public function post(): never { throw new \LogicException('Unexpected fallback'); }
        };
        $transport = new RecordingHttpTransport();
        $registry = new ClientRegistry($legacy, static fn(): array => ['93.184.216.34']);
        $options = ['transport' => $transport, 'http_client' => $legacy] + self::PRODUCTION;
        self::assertTrue(HttpClientPolicy::isProductionSafe($options));
        $registry->registerHttp('api', $options);
        $registry->get('api')->select('SELECT 1');
        self::assertSame(array_fill(0, 4, ['93.184.216.34']), array_column($transport->calls, 1));
    }

    private function assertRefused(callable $action, string $expected): void
    {
        try {
            $action();
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($expected, $error->getMessage());
            self::assertStringNotContainsString('synthetic-credential', $error->getMessage());
            self::assertStringNotContainsString('synthetic-token', $error->getMessage());
            self::assertStringNotContainsString("\n", $error->getMessage());
            return;
        }
        self::fail('Expected client policy refusal');
    }
}

final class RecordingHttpTransport implements HttpTransportInterface
{
    public array $calls = [];

    public function __construct(private readonly bool $pinning = true) {}

    public function supportsIpPinning(): bool { return $this->pinning; }

    public function postJson(string $uri, array $headers, string $jsonBody, float $timeoutSeconds, ?array $pinnedIps = null): HttpTransportResponse
    {
        $this->calls[] = [$uri, $pinnedIps];
        return self::data(count($this->calls));
    }

    public function postForm(string $uri, array $headers, array $formParams, float $timeoutSeconds, ?array $pinnedIps = null): HttpTransportResponse
    {
        $this->calls[] = [$uri, $pinnedIps];
        return self::token();
    }

    public static function token(): HttpTransportResponse
    {
        return new HttpTransportResponse(200, '{"access_token":"synthetic-token","expires_in":3600}');
    }

    public static function data(int $attempt): HttpTransportResponse
    {
        return $attempt === 2
            ? new HttpTransportResponse(401, '{}')
            : new HttpTransportResponse(200, '{"rows":[{"v":false,"n":1},{"v":null,"n":2}]}');
    }
}

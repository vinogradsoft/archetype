<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\NativeHttpTransport;
use PHPUnit\Framework\TestCase;

final class NativeHttpTransportDnsPinningTest extends TestCase
{
    public function testResolveProviderInjectsCurloptResolve(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => ['93.184.216.34'],
        );

        $transport->postJson('https://api.example.test/select', ['Accept' => 'application/json'], '{}', 1.0);

        self::assertArrayHasKey(CURLOPT_RESOLVE, $capturedOptions);
        self::assertSame(['api.example.test:443:93.184.216.34'], $capturedOptions[CURLOPT_RESOLVE]);
    }

    public function testResolveProviderWithExplicitPort(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => ['93.184.216.34'],
        );

        $transport->postJson('https://api.example.test:8443/select', [], '{}', 1.0);

        self::assertSame(['api.example.test:8443:93.184.216.34'], $capturedOptions[CURLOPT_RESOLVE]);
    }

    public function testResolveProviderWithHttpDefaultPort(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => ['93.184.216.34'],
        );

        $transport->postJson('http://api.example.test/select', [], '{}', 1.0);

        self::assertSame(['api.example.test:80:93.184.216.34'], $capturedOptions[CURLOPT_RESOLVE]);
    }

    public function testResolveProviderReturningEmptySkipsCurloptResolve(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => [],
        );

        $transport->postJson('https://api.example.test/select', [], '{}', 1.0);

        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $capturedOptions);
    }

    public function testNoResolveProviderSkipsCurloptResolve(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
        );

        $transport->postJson('https://api.example.test/select', [], '{}', 1.0);

        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $capturedOptions);
    }

    public function testResolveProviderMultipleIps(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        );

        $transport->postJson('https://api.example.test/select', [], '{}', 1.0);

        self::assertSame(
            ['api.example.test:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'],
            $capturedOptions[CURLOPT_RESOLVE],
        );
    }

    public function testResolveProviderReceivesCorrectHostAndPort(): void
    {
        $capturedHost = '';
        $capturedPort = 0;

        $transport = new NativeHttpTransport(
            curlPerformer: static fn(string $uri, array $options): array => ['statusCode' => 200, 'body' => '{"ok":true}'],
            resolveProvider: static function (string $host, int $port) use (&$capturedHost, &$capturedPort): array {
                $capturedHost = $host;
                $capturedPort = $port;
                return ['93.184.216.34'];
            },
        );

        $transport->postJson('https://api.example.test:9443/select', [], '{}', 1.0);

        self::assertSame('api.example.test', $capturedHost);
        self::assertSame(9443, $capturedPort);
    }

    public function testIpLiteralUriSkipsResolveProvider(): void
    {
        $providerCalled = false;

        $transport = new NativeHttpTransport(
            curlPerformer: static fn(string $uri, array $options): array => ['statusCode' => 200, 'body' => '{"ok":true}'],
            resolveProvider: static function (string $host, int $port) use (&$providerCalled): array {
                $providerCalled = true;
                return ['93.184.216.34'];
            },
        );

        $transport->postJson('https://93.184.216.34/select', [], '{}', 1.0);

        self::assertFalse($providerCalled, 'Resolve provider must not be called for IP literal URIs');
    }

    /**
     * Policy: strict_dns_resolution=false + unresolved host → no pinning.
     *
     * When the resolve provider returns [] (e.g. DNS returns no records under non-strict mode),
     * CURLOPT_RESOLVE is not set and cURL resolves freely. This preserves current non-strict
     * semantics.
     */
    public function testNonStrictUnresolvedHostSkipsPinningPolicy(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            // Simulates non-strict mode where DNS returns empty → no pinning.
            resolveProvider: static fn(string $host, int $port): array => [],
        );

        $transport->postJson('https://unresolvable.example.test/select', [], '{}', 1.0);

        self::assertArrayNotHasKey(
            CURLOPT_RESOLVE,
            $capturedOptions,
            'Non-strict unresolved host must skip pinning (current semantics preserved)',
        );
    }

    public function testPostFormAlsoPinsResolvedIps(): void
    {
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedOptions): array {
                $capturedOptions = $options;
                return ['statusCode' => 200, 'body' => '{"ok":true}'];
            },
            resolveProvider: static fn(string $host, int $port): array => ['93.184.216.34'],
        );

        $transport->postForm('https://api.example.test/token', [], ['grant_type' => 'client_credentials'], 1.0);

        self::assertArrayHasKey(CURLOPT_RESOLVE, $capturedOptions);
        self::assertSame(['api.example.test:443:93.184.216.34'], $capturedOptions[CURLOPT_RESOLVE]);
    }
}

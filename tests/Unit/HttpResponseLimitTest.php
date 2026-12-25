<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpClient;
use Archetype\Database\HttpClientFactory;
use Archetype\Database\HttpClientPolicy;
use Archetype\Database\HttpResponseTooLarge;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\InvalidHttpInput;
use Archetype\Database\NativeHttpTransport;
use Archetype\Database\OAuth2ClientCredentialsTokenProvider;
use Archetype\Database\SimpleHttpAccess;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpResponseLimitTest extends TestCase
{
    private const array CONFIG = [
        'base_uri' => 'https://api.example.test',
        'strict_dns_resolution' => true,
        'host_allowlist' => ['api.example.test'],
    ];
    private const array OAUTH = [
        'token_url' => 'https://api.example.test/token?key=private-key',
        'client_id' => 'app',
        'client_secret' => 'private-credential',
    ];
    private const string TOKEN = '{"access_token":"private-token","expires_in":3600}';

    private static function factory(): HttpClientFactory
    {
        return new HttpClientFactory(dnsResolver: static fn(): array => ['93.184.216.34']);
    }

    public static function invalidLimits(): iterable
    {
        foreach ([null, false, true, 0, -1, 1.0, '512', [], 67_108_865, PHP_INT_MAX] as $value) {
            yield [$value];
        }
    }

    /** @dataProvider invalidLimits */
    public function testPolicyAndFactoryRejectTheSameInvalidSetting(mixed $value): void
    {
        $config = ['max_response_bytes' => $value] + self::CONFIG;
        $violation = HttpClientPolicy::productionViolation($config);
        self::assertStringStartsWith('max_response_bytes', $violation ?? '');
        $this->expectException(InvalidHttpInput::class);
        $this->expectExceptionMessage($violation);
        self::factory()->create('api', $config);
    }

    public function testDirectEntryPointsValidateBeforeSending(): void
    {
        $transport = new NativeHttpTransport(static fn() => self::fail('Unexpected request'));
        foreach ([0, -1, 67_108_865] as $limit) {
            foreach ([
                fn() => new HttpClient($transport, new SimpleHttpAccess('api', self::CONFIG['base_uri']), maxResponseBytes: $limit),
                fn() => new OAuth2ClientCredentialsTokenProvider('app', $transport, 'https://api.example.test', 'id', 'secret', maxResponseBytes: $limit),
                fn() => $transport->postJson(self::CONFIG['base_uri'], [], '{}', 1.0, maxResponseBytes: $limit),
                fn() => $transport->postForm(self::CONFIG['base_uri'], [], [], 1.0, maxResponseBytes: $limit),
            ] as $call) {
                try {
                    $call();
                    self::fail('Invalid maximum accepted');
                } catch (InvalidHttpInput $error) {
                    self::assertStringContainsString('max_response_bytes', $error->getMessage());
                }
            }
        }
    }

    public static function bodies(): iterable
    {
        foreach (['postJson' => '{}', 'postForm' => []] as $method => $input) {
            foreach ([200, 503] as $status) {
                foreach (['Жabc', 'Жabcd', 'Жabcde'] as $output) {
                    foreach ([[$output], str_split($output, 2), [substr($output, 0, 1), substr($output, 1)]] as $chunks) {
                        yield [$method, $input, $status, $chunks];
                    }
                }
            }
        }
    }

    /** @dataProvider bodies */
    public function testNativeTransportAcceptsOnlyWholeChunksWithinTheByteLimit(
        string $method,
        string|array $input,
        int $status,
        array $chunks,
    ): void {
        $calls = $accepted = 0;
        $transport = new NativeHttpTransport(
            static function (string $uri, array $options) use (&$calls, &$accepted, $chunks, $status): int {
                ++$calls;
                $write = $options[CURLOPT_WRITEFUNCTION];
                foreach ($calls === 1 ? $chunks : ['ok'] as $chunk) {
                    $length = $write(null, $chunk);
                    if ($length === 0) {
                        // A short write aborts cURL. Even the error message can contain sensitive data.
                        throw new \RuntimeException('write error private-body ' . $uri);
                    }
                    $accepted += $length;
                }
                return $status;
            },
        );
        $send = fn() => $transport->$method(self::OAUTH['token_url'], ['Authorization' => 'Bearer private-token'], $input, 1.0, null, 6);
        $body = implode('', $chunks);
        if (strlen($body) > 6) {
            $this->assertTooLarge($send);
            self::assertSame(strlen($body) - strlen(end($chunks)), $accepted);
        } else {
            $response = $send();
            self::assertSame($status, $response->statusCode);
            self::assertSame($body, $response->body);
            self::assertSame(strlen($body), $accepted);
        }
        self::assertSame('ok', $send()->body);
        self::assertSame(2, $calls);
    }

    public static function dataErrors(): iterable
    {
        foreach ([200, 401, 429, 503] as $status) {
            yield [$status];
        }
    }

    /** @dataProvider dataErrors */
    public function testOversizedReturnedStringStopsBeforeDecodingRefreshOrRetry(int $status): void
    {
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->method('supportsIpPinning')->willReturn(true);
        $transport->expects(self::once())->method('postForm')->willReturn(new HttpTransportResponse(200, self::TOKEN));
        $transport->expects(self::once())->method('postJson')->willReturn(new HttpTransportResponse(
            $status, str_pad('private-body', 65),
        ));
        $log = [];
        $client = self::factory()->create('api', [
            'max_response_bytes' => 64,
            'oauth' => self::OAUTH,
            'transport' => $transport,
            'logger' => static function (...$args) use (&$log): void { $log[] = $args; },
        ] + self::CONFIG);
        $this->assertTooLarge(fn() => $client->select('SELECT 1'));
        self::assertCount(1, $log);
        self::assertStringNotContainsString('private-', serialize($log));
    }

    public static function tokenErrors(): iterable
    {
        foreach ([200, 400, 503] as $status) {
            yield [$status];
        }
    }

    /** @dataProvider tokenErrors */
    public function testFailedTokenIsNeverStoredOrUsedForADataRequest(int $status): void
    {
        $calls = [];
        $transport = $this->createStub(HttpTransportInterface::class);
        $transport->method('supportsIpPinning')->willReturn(true);
        $transport->method('postForm')->willReturnCallback(static function (...$args) use ($status, &$calls) {
            $calls[] = ['form', $args[5]];
            return count($calls) === 1
                ? new HttpTransportResponse($status, str_pad(self::TOKEN, 65))
                : new HttpTransportResponse(200, str_pad(self::TOKEN, 64));
        });
        $transport->method('postJson')->willReturnCallback(static function (...$args) use (&$calls) {
            $calls[] = ['json', $args[5]];
            return new HttpTransportResponse(200, str_pad('[]', 64));
        });
        $client = self::factory()->create('api', [
            'max_response_bytes' => 64,
            'oauth' => self::OAUTH + ['include_error_body_in_exception' => true],
            'transport' => $transport,
        ] + self::CONFIG);
        $this->assertTooLarge(fn() => $client->select('SELECT 1'));
        self::assertSame([['form', 64]], $calls);
        self::assertSame([], $client->select('SELECT 2'));
        self::assertSame([['form', 64], ['form', 64], ['json', 64]], $calls);
    }

    public function testExcessDuringTokenRefreshIsNotRetriedAsATransportFailure(): void
    {
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->method('supportsIpPinning')->willReturn(true);
        $transport->expects(self::exactly(2))->method('postForm')->willReturnOnConsecutiveCalls(
            new HttpTransportResponse(200, self::TOKEN),
            self::throwException(new HttpResponseTooLarge(64)),
        );
        $transport->expects(self::once())->method('postJson')->willReturn(new HttpTransportResponse(401, '{}'));
        $client = self::factory()->create('api', [
            'max_response_bytes' => 64,
            'oauth' => self::OAUTH,
            'transport' => $transport,
        ] + self::CONFIG);
        $this->assertTooLarge(fn() => $client->select('SELECT 1'));
    }

    public function testUnboundedPostObjectCannotBecomeATransportEvenWithDelegatedResolution(): void
    {
        $legacy = new class {
            public function post(): never { TestCase::fail('Unexpected request'); }
        };
        $this->expectException(InvalidHttpInput::class);
        $this->expectExceptionMessage('HttpTransportInterface');
        self::factory()->create('api', [
            'http_client' => $legacy,
            'allow_private_network' => true,
            'base_uri' => 'https://api.example.test',
        ]);
    }

    public function testSharedNativeTransportUsesPerClientLimitsForDataAndToken(): void
    {
        $calls = [];
        $transport = new NativeHttpTransport(static function (string $uri, array $options) use (&$calls): int {
            $form = str_contains($uri, '/token');
            $calls[] = $form ? 'token' : 'data';
            $options[CURLOPT_WRITEFUNCTION](null, $form ? self::TOKEN : '[]');
            return 200;
        });
        $factory = new HttpClientFactory($transport, static fn(): array => ['93.184.216.34']);
        $withToken = $factory->create('api', ['max_response_bytes' => 6, 'oauth' => self::OAUTH] + self::CONFIG);
        $oneByte = $factory->create('small', ['max_response_bytes' => 1] + self::CONFIG);
        $normal = $factory->create('default', self::CONFIG);
        $this->assertTooLarge(fn() => $withToken->select('SELECT 1'));
        $this->assertTooLarge(fn() => $oneByte->select('SELECT 1'));
        self::assertSame([], $normal->select('SELECT 1'));
        self::assertSame(['token', 'data', 'data'], $calls);
    }

    public function testDefaultsAndConfiguredMaximumReachEachAttemptOfNormalRetries(): void
    {
        foreach ([4_194_304 => [], 67_108_864 => ['max_response_bytes' => 67_108_864]] as $limit => $config) {
            self::assertTrue(HttpClientPolicy::isProductionSafe($config + self::CONFIG));
            foreach ([429, 503] as $transient) {
                $limits = [];
                $transport = $this->createStub(HttpTransportInterface::class);
                $transport->method('supportsIpPinning')->willReturn(true);
                $transport->method('postJson')->willReturnCallback(static function (...$args) use (&$limits, $transient) {
                    $limits[] = $args[5];
                    return count($limits) === 1
                        ? new HttpTransportResponse($transient, 'temporary')
                        : new HttpTransportResponse(200, '[]');
                });
                $client = self::factory()->create('api', ['transport' => $transport] + $config + self::CONFIG);
                self::assertSame([], $client->select('SELECT 1'));
                self::assertSame([$limit, $limit], $limits);
            }
        }
    }

    public static function decorators(): iterable
    {
        yield 'transport' => [\RuntimeException::class];
        yield 'decoder' => [\JsonException::class];
    }

    /** @dataProvider decorators */
    public function testSizeErrorSurvivesADecoratorWithoutItsMessageOrCauseChain(string $wrapper): void
    {
        foreach (['postJson', 'postForm'] as $method) {
            $transport = $this->createMock(HttpTransportInterface::class);
            $transport->expects(self::once())->method($method)->willThrowException(
                new $wrapper('private-body', 0, new HttpResponseTooLarge(6)),
            );
            $request = $method === 'postJson'
                ? fn() => (new HttpClient($transport, new SimpleHttpAccess('api', self::CONFIG['base_uri']), maxResponseBytes: 6))->select('SELECT 1')
                : fn() => (new OAuth2ClientCredentialsTokenProvider('app', $transport, self::OAUTH['token_url'], 'app', 'secret', maxResponseBytes: 6))->getToken();
            $this->assertTooLarge($request);
        }
    }

    private function assertTooLarge(callable $call): void
    {
        try {
            $call();
            self::fail('Expected a response size error');
        } catch (HttpResponseTooLarge $error) {
            self::assertStringContainsString('max_response_bytes', $error->getMessage());
            self::assertStringNotContainsString('private-', (string)$error);
            self::assertNull($error->getPrevious());
        }
    }
}

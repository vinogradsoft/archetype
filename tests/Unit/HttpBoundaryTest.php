<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpClient;
use Archetype\Database\HttpClientFactory;
use Archetype\Database\HttpClientPolicy;
use Archetype\Database\HttpSecurityValidator;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\NativeHttpTransport;
use Archetype\Database\OAuth2ClientCredentialsTokenProvider;
use Archetype\Database\ObjectHttpTransportBridge;
use Archetype\Database\SimpleHttpAccess;
use Archetype\Database\TokenProvider;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpBoundaryTest extends TestCase
{
    private const string URI = 'https://api.example.test';
    private const array CONFIG = [
        'base_uri' => self::URI, 'strict_dns_resolution' => true, 'host_allowlist' => ['api.example.test'],
    ];

    private function factory(): HttpClientFactory
    {
        return new HttpClientFactory(dnsResolver: static fn(string $host): array => ['8.8.8.8']);
    }

    public function testTheFactoryAllowsAnAbsentOrEmptyListWhileProductionRequiresHosts(): void
    {
        foreach ([[], ['host_allowlist' => null], ['host_allowlist' => []], ['host_allowlist' => ',,']] as $options) {
            $config = $options + ['base_uri' => self::URI, 'strict_dns_resolution' => true];
            self::assertInstanceOf(HttpClient::class, $this->factory()->create('example', $config));
            self::assertSame(
                'host_allowlist must be configured (non-empty) in production',
                HttpClientPolicy::productionViolation($config),
            );
        }
    }

    public function testBothProfilesUseTheSameHostSpellingAndKeepNumericNamesAsStrings(): void
    {
        foreach (['API.EXAMPLE.TEST,,api.example.test,0', ['API.EXAMPLE.TEST', '', 'api.example.test', '0']] as $raw) {
            self::assertSame(['api.example.test', '0'], HttpSecurityValidator::normalizeHostAllowlist($raw, 'example'));
            $config = ['host_allowlist' => $raw] + self::CONFIG;
            self::assertNull(HttpClientPolicy::productionViolation($config));
            self::assertInstanceOf(HttpClient::class, $this->factory()->create('example', $config));
        }
    }

    public function testBothProfilesMatchSchemeAndHostCaseInsensitively(): void
    {
        $config = ['base_uri' => 'HTTPS://API.EXAMPLE.TEST'] + self::CONFIG;
        self::assertNull(HttpClientPolicy::productionViolation($config));
        self::assertInstanceOf(HttpClient::class, $this->factory()->create('example', $config));
    }

    public function testInvalidListsAreRejectedByFactoryValidatorAndPolicy(): void
    {
        foreach ([false, 0, [1], 'api.example.test, bad', ["api.\nexample.test"], ['*'], ['-api.test']] as $raw) {
            $config = ['host_allowlist' => $raw] + self::CONFIG;
            self::assertStringStartsWith('host_allowlist', HttpClientPolicy::productionViolation($config));
            $error = $this->failure(fn() => HttpSecurityValidator::normalizeHostAllowlist($raw, 'example'));
            self::assertSame($error, $this->failure(fn() => $this->factory()->create('example', $config)));
        }
    }

    public function testPolicyDoesNotTrimAnInvalidHostThatTheFactoryWouldReject(): void
    {
        $config = ['base_uri' => 'https:// api.example.test/path'] + self::CONFIG;
        self::assertStringContainsString('is invalid', $this->failure(fn() => $this->factory()->create('example', $config)));
        self::assertSame('base_uri must include valid host', HttpClientPolicy::productionViolation($config));
    }

    public function testControlPrefixesAreInvalidForBothRequestTypes(): void
    {
        $uri = 'https://-api.example.test';
        foreach ([
            'base_uri' => ['base_uri' => $uri],
            'oauth.token_url' => ['oauth' => ['client_id' => 'id', 'client_secret' => 'secret', 'token_url' => $uri]],
        ] as $field => $overrides) {
            $config = $overrides + self::CONFIG;
            self::assertSame("{$field} must include valid host", HttpClientPolicy::productionViolation($config));
            self::assertStringContainsString("{$field} host '-api.example.test' is invalid",
                $this->failure(fn() => $this->factory()->create('api', $config)));
        }
    }

    public function testUnlistedHostsHaveTheSameLabelLimitsAsOtherInvalidInput(): void
    {
        $host = implode('.', array_fill(0, 6, str_repeat('a', 50)));
        $config = ['host_allowlist' => [$host . '*']] + self::CONFIG;
        self::assertSame(
            "host_allowlist contains invalid host '" . substr($host, 0, 128) . "...'",
            HttpClientPolicy::productionViolation($config),
        );
        self::assertSame(
            "Http client 'api' host_allowlist contains invalid host '" . substr($host, 0, 256) . "...'",
            $this->failure(fn() => $this->factory()->create('api', $config)),
        );
        $host = implode('.', array_fill(0, 4, str_repeat('a', 50)));
        foreach (['base_uri', 'oauth.token_url'] as $field) {
            $config = self::CONFIG;
            if ($field === 'base_uri') {
                $config['base_uri'] = 'https://' . $host;
            } else {
                $config['oauth'] = ['client_id' => 'id', 'client_secret' => 'secret', 'token_url' => 'https://' . $host];
            }
            self::assertSame(
                "{$field} host '" . substr($host, 0, 128) . "...' must be listed in host_allowlist",
                HttpClientPolicy::productionViolation($config),
            );
            self::assertStringContainsString(
                "{$field} host '{$host}' is not in host_allowlist",
                $this->failure(fn() => $this->factory()->create('api', $config)),
            );
        }
    }

    public function testInvalidPortOmitsTheUnparseableLocation(): void
    {
        $config = ['base_uri' => 'https://user:password@api.example.test:invalid/db?extra=value#data'] + self::CONFIG;
        self::assertSame('base_uri must be absolute https URI in production', HttpClientPolicy::productionViolation($config));
        self::assertSame(
            "Http client 'api' base_uri is invalid URI: <redacted>",
            $this->failure(fn() => $this->factory()->create('api', $config)),
        );
    }

    public function testBothTransportsRequireAHostAsWellAsAnHttpScheme(): void
    {
        $native = new NativeHttpTransport(static fn() => ['statusCode' => 200, 'body' => '[]']);
        $bridge = new ObjectHttpTransportBridge(new class {
            public function post(): never { TestCase::fail('Unexpected bridge request'); }
        });
        foreach ([$native, $bridge] as $transport) {
            $error = $this->failure(fn() => $transport->postForm('https:/no-host?private', [], [], 1));
            self::assertStringContainsString('supports only absolute http(s) URIs', $error);
            self::assertStringNotContainsString('private', $error);
        }
    }

    public static function flags(): iterable
    {
        foreach ([true, 1, 1.0, '1', 'true', ' Yes ', 'ON'] as $value) {
            yield [$value, true];
        }
        foreach ([false, 0, 0.0, '0', 'false', ' No ', 'OFF', null] as $value) {
            yield [$value, false];
        }
        foreach (['unknown', '', 2, 0.1, []] as $value) {
            yield [$value, null];
        }
    }

    /** @dataProvider flags */
    public function testBothProfilesInterpretTheSameStrictDnsFlag(mixed $raw, ?bool $expected): void
    {
        $config = ['strict_dns_resolution' => $raw] + self::CONFIG;
        $factory = new HttpClientFactory(dnsResolver: static fn(string $host): array => []);
        $violation = HttpClientPolicy::productionViolation($config);
        if ($expected === null) {
            self::assertStringStartsWith('strict_dns_resolution must be boolean', $violation);
            self::assertSame("Http client 'example' {$violation}", $this->failure(fn() => $factory->create('example', $config)));
        } elseif ($expected) {
            self::assertNull($violation);
            self::assertStringContainsString('could not be resolved', $this->failure(fn() => $factory->create('example', $config)));
        } else {
            self::assertSame('strict_dns_resolution must be enabled in production', $violation);
            self::assertInstanceOf(HttpClient::class, $factory->create('example', $config));
        }
    }

    public function testOAuthShapeIsSharedButTheFirstRequiredFieldIsContextual(): void
    {
        $config = ['oauth' => ['extra_form' => 'bad']] + self::CONFIG;
        self::assertSame('oauth.client_id is required', HttpClientPolicy::productionViolation($config));
        self::assertSame(
            "Http client 'example' oauth.token_url is required",
            $this->failure(fn() => $this->factory()->create('example', $config)),
        );
        $oauth = ['client_id' => 'id', 'client_secret' => 'secret', 'token_url' => self::URI . '/token'];
        foreach ([
            ['oauth' => 'bad'],
            ['oauth' => $oauth + ['extra_form' => 0]],
            ['oauth' => $oauth + ['include_error_body_in_exception' => 'unknown']],
            ['allow_private_network' => 'unknown'],
        ] as $options) {
            $config = $options + self::CONFIG;
            $violation = HttpClientPolicy::productionViolation($config);
            self::assertNotNull($violation);
            self::assertSame("Http client 'example' {$violation}", $this->failure(fn() => $this->factory()->create('example', $config)));
        }
    }

    public function testStrictDnsAliasIsOnlyUsedForAnAbsentOrNullPrimaryOption(): void
    {
        $config = ['base_uri' => self::URI, 'host_allowlist' => ['api.example.test'], 'strictDnsResolution' => 'yes'];
        $factory = new HttpClientFactory(dnsResolver: static fn(): array => []);
        foreach ([$config, ['strict_dns_resolution' => null] + $config] as $options) {
            self::assertNull(HttpClientPolicy::productionViolation($options));
            self::assertStringContainsString('could not be resolved', $this->failure(fn() => $factory->create('api', $options)));
        }
        $config['strict_dns_resolution'] = '0';
        self::assertSame('strict_dns_resolution must be enabled in production', HttpClientPolicy::productionViolation($config));
        self::assertInstanceOf(HttpClient::class, $factory->create('api', $config));
    }

    public static function headerBoundaries(): iterable
    {
        foreach (['client', 'bridge-json', 'bridge-form', 'native-json', 'native-form', 'factory', 'policy'] as $boundary) {
            yield $boundary => [$boundary];
        }
    }

    /** @dataProvider headerBoundaries */
    public function testInvalidHeadersFailBeforeSendingAndKeepErrorsOnOneLine(string $boundary): void
    {
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->expects(self::never())->method('postJson');
        $native = new NativeHttpTransport(static fn() => self::fail('Unexpected native request'));
        $bridge = new ObjectHttpTransportBridge(new class {
            public function post(): never { TestCase::fail('Unexpected bridge request'); }
        });
        $check = fn(array $headers) => match ($boundary) {
            'client' => (new HttpClient($transport, new SimpleHttpAccess('api', self::URI, $headers)))->select('SELECT 1'),
            'bridge-json' => $bridge->postJson(self::URI, $headers, '{}', 1),
            'bridge-form' => $bridge->postForm(self::URI, $headers, [], 1),
            'native-json' => $native->postJson(self::URI, $headers, '{}', 1),
            'native-form' => $native->postForm(self::URI, $headers, [], 1),
            'factory' => $this->factory()->create('api', ['headers' => $headers] + self::CONFIG),
            'policy' => HttpClientPolicy::assertProductionSafe(['headers' => $headers] + self::CONFIG),
        };
        foreach ([[0 => 'v'], ['' => 'v'], ["A\n" => 'v'], [' Header' => 'v'], ['A:B' => 'v'],
            ['A' => []], ['A' => "private\rvalue"], ['A' => "private\nvalue"], ['A' => "private\0value"]] as $headers) {
            $message = $this->failure(fn() => $check($headers));
            self::assertStringContainsString('header', $message);
            self::assertStringNotContainsString('private', $message);
        }

        $input = "A\nB\rC\0D\x1b" . str_repeat('x', 300);
        $limit = $boundary === 'policy' ? 128 : 256;
        $expected = substr('A\nB\rC\0D' . str_repeat('x', 300), 0, $limit) . '...';
        self::assertStringContainsString("'{$expected}'", $this->failure(fn() => $check([$input => 'v'])));
    }

    public function testValidHeadersKeepTheTransportSpecificFormat(): void
    {
        $headers = ['X-Count' => 0, 'X-Flag' => false, 'X-Empty' => null, 'X-Text' => "a\tb"];
        $expected = ['X-Count' => '0', 'X-Flag' => '', 'X-Empty' => '', 'X-Text' => "a\tb"];
        $legacy = new class {
            public array $options;
            public function post(string $uri, array $options): object
            {
                $this->options = $options;
                return $this;
            }
            public function getStatusCode(): int { return 200; }
            public function getBody(): string { return '[]'; }
        };
        self::assertNull(HttpClientPolicy::productionViolation(['headers' => $headers] + self::CONFIG));
        $config = ['headers' => $headers, 'http_client' => $legacy, 'allow_private_network' => true, 'base_uri' => self::URI];
        self::assertSame([], $this->factory()->create('api', $config)->select('SELECT 1'));
        self::assertSame($expected + ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $legacy->options['headers']);
        $native = new NativeHttpTransport(static function (string $uri, array $options): array {
            self::assertSame(['X-Count: 0', 'X-Flag: ', 'X-Empty: ', "X-Text: a\tb"], $options[CURLOPT_HTTPHEADER]);
            return ['statusCode' => 201, 'body' => 'ok'];
        });
        self::assertSame(201, $native->postForm(self::URI, $headers, [], 2)->statusCode);
    }

    public function testRefreshedAuthorizationIsValidatedBeforeCallingACustomTransport(): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->expects(self::once())->method('refresh');
        $provider->method('getToken')->willReturn('first', "invalid\nvalue");
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->expects(self::once())->method('postJson')->willReturn(new HttpTransportResponse(401, '{}'));
        $client = new HttpClient($transport, new SimpleHttpAccess('api', self::URI, tokenProvider: $provider));
        self::assertStringContainsString("header 'Authorization' value contains forbidden characters", $this->failure(fn() => $client->select('SELECT 1')));
    }

    public static function failures(): iterable
    {
        foreach (['native', 'bridge', 'bridge body', 'oauth', 'client', 'json'] as $boundary) {
            yield $boundary => [$boundary];
        }
    }

    /** @dataProvider failures */
    public function testRequestUriIsRemovedBeforeRedactingOrTruncatingTheError(string $boundary): void
    {
        $uri = 'https://user:private@example.test:8443/data?other=private&token=value#private';
        $message = static fn(string $url): string => "Failed at {$url}\r\nBearer private " . str_repeat('x', 600);
        $native = new NativeHttpTransport(static fn(string $url) => throw new \RuntimeException($message($url)));
        $bridge = new ObjectHttpTransportBridge(new class ($message, $boundary) {
            private string $uri;
            public function __construct(private \Closure $message, private string $boundary) {}
            public function post(string $uri): object
            {
                $this->uri = $uri;
                if ($this->boundary === 'bridge') {
                    throw new \RuntimeException(($this->message)($uri));
                }
                return $this;
            }
            public function getStatusCode(): int { return 200; }
            public function getBody(): never { throw new \RuntimeException(($this->message)($this->uri)); }
        });
        $transport = $this->createStub(HttpTransportInterface::class);
        $transport->method('postForm')->willThrowException(new \RuntimeException($message($uri)));
        $transport->method('postJson')->willReturnCallback(static fn(string $url) => throw (
            $boundary === 'json' ? new \JsonException($message($url)) : new \RuntimeException($message($url))
        ));
        $error = $this->failure(fn() => match ($boundary) {
            'native' => $native->postJson($uri, [], '{}', 1),
            'bridge', 'bridge body' => $bridge->postForm($uri, [], [], 1),
            'oauth' => (new OAuth2ClientCredentialsTokenProvider('api', $transport, $uri, 'id', 'secret'))->getToken(),
            'client', 'json' => (new HttpClient($transport, new SimpleHttpAccess('api', $uri)))->select('SELECT 1'),
        });
        self::assertStringContainsString('Failed at https://example.test:8443/data\r\nBearer <redacted>', $error);
        self::assertStringNotContainsString('private', $error);
        self::assertStringNotContainsString('token=', $error);
        self::assertStringEndsWith('...', $error);
        self::assertSame(515, strlen(substr($error, strpos($error, 'Failed at '))));
    }

    public function testFactoryKeepsTheClientNameOnOneLine(): void
    {
        $message = $this->failure(fn() => $this->factory()->create("line\nbreak", []));
        self::assertStringContainsString('line\nbreak', $message);
    }

    public function testHeaderValueErrorsAlsoLimitThePrintedName(): void
    {
        $headers = [str_repeat('X', 300) => "not\nallowed"];
        $config = ['headers' => $headers] + self::CONFIG;
        self::assertSame(
            'headers.' . str_repeat('X', 128) . '... contains forbidden characters',
            HttpClientPolicy::productionViolation($config),
        );
        self::assertStringContainsString(
            "'" . str_repeat('X', 256) . "...'",
            $this->failure(fn() => $this->factory()->create('api', $config)),
        );
    }

    private function failure(callable $run): string
    {
        try {
            $run();
            self::fail('Expected a rejection');
        } catch (\RuntimeException $error) {
            self::assertDoesNotMatchRegularExpression('/[\r\n\x00\x1b]/', $error->getMessage());
            return $error->getMessage();
        }
    }
}

<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpSecurityValidator;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpSecurityValidatorTest extends TestCase
{
    public static function specialUseAddresses(): iterable
    {
        foreach ([
            '100.64.0.0', '100.127.255.255', '192.0.0.10', '192.0.2.1', '192.88.99.1',
            '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1', '224.0.0.1',
            '64:ff9b::1', '64:ff9b:1::1', '100::1', '2001::1', '2001:1ff::1', '2001:db8::1',
            '2002::1', '3fff:fff::1', 'ff02::1', '::ffff:192.0.2.1',
        ] as $ip) {
            yield $ip => [$ip];
        }
    }

    /** @dataProvider specialUseAddresses */
    public function testEveryAnswerMustBePublicIncludingForOAuth(string $ip): void
    {
        $resolve = static fn() => ['8.8.8.8', $ip];
        $endpoint = ['oauth.token_url', 'https://auth.example.test/token'];
        $internal = new HttpSecurityValidator($resolve, allowPrivateNetwork: true, strictDnsResolution: true);
        self::assertSame($resolve(), $internal->requestIps(...$endpoint));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("oauth.token_url host 'auth.example.test' resolves to private/reserved IP '{$ip}'");
        (new HttpSecurityValidator($resolve))->requestIps(...$endpoint);
    }

    public function testSharedAddressSpaceBoundariesAlsoApplyToLiteralHosts(): void
    {
        $validator = new HttpSecurityValidator(static fn() => self::fail('Unexpected DNS lookup'));
        foreach (['100.63.255.255', '100.128.0.0'] as $ip) {
            self::assertSame([$ip], $validator->requestIps('base_uri', "https://{$ip}"));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("base_uri points to private/reserved IP '100.64.0.1'");
        $validator->requestIps('base_uri', 'https://100.64.0.1');
    }

    public function testNumericHostsWithTrailingDotCannotBeDelegatedToDns(): void
    {
        $validator = new HttpSecurityValidator(static fn(string $host) => ['8.8.8.8']);
        self::assertSame(['8.8.8.8'], $validator->requestIps('base_uri', 'https://api.example.test.'));
        foreach (['192.0.2.1.', '0xc0000201.', '192.1.'] as $host) {
            try {
                $validator->requestIps('base_uri', "https://{$host}");
                self::fail('Expected ambiguous numeric host rejection');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString("host '{$host}' is invalid", $e->getMessage());
            }
        }
    }

    public function testMalformedResolverResultCannotBecomeAnEmptyIpList(): void
    {
        $validator = new HttpSecurityValidator(static fn() => false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DNS resolution failed');
        $validator->validateHttpEndpoint('base_uri', 'https://api.example.test');
    }

    public function testEndpointAndAllowlistRequireValidDnsLabels(): void
    {
        $validator = new HttpSecurityValidator(static fn() => ['8.8.8.8']);
        self::assertSame(['8.8.8.8'], $validator->requestIps('base_uri', 'https://api-1.example.test.'));
        foreach (['-api.test', 'api.-test', 'api-.test', '.api.test', 'api..test', str_repeat('a', 64) . '.test'] as $host) {
            self::assertFalse(HttpSecurityValidator::isValidHost($host));
            foreach ([
                fn() => $validator->requestIps('base_uri', "https://{$host}"),
                fn() => HttpSecurityValidator::normalizeHostAllowlist([$host]),
            ] as $validate) {
                try {
                    $validate();
                    self::fail('Accepted an invalid DNS label');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('invalid', $error->getMessage());
                }
            }
        }
    }

    public function testResolverMayReturnSparseKeysButAllAddressesAreChecked(): void
    {
        $ips = [2 => ' 8.8.8.8 ', 5 => '8.8.8.8', 9 => '2001:4860:4860::8888'];
        $validator = new HttpSecurityValidator(static fn(string $host): array => $ips);
        $endpoint = ['base_uri', 'https://api.example.test'];
        self::assertSame(['8.8.8.8', '2001:4860:4860::8888'], $validator->validateHttpEndpoint(...$endpoint));

        $mixed = new HttpSecurityValidator(static fn(string $host): array => $ips + [15 => '127.0.0.1']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("resolves to private/reserved IP '127.0.0.1'");
        $mixed->validateHttpEndpoint(...$endpoint);
    }

    public function testValidationRedactsUserinfoAndQueryInExceptionMessage(): void
    {
        $validator = new HttpSecurityValidator();

        try {
            $validator->validateHttpEndpoint(
                endpointName: 'base_uri',
                uri: 'ftp://user:pass@api.example.test/path?token=secret#frag',
            );
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('must be absolute http(s) URI', $e->getMessage());
            self::assertStringNotContainsString('user:pass', $e->getMessage());
            self::assertStringNotContainsString('token=secret', $e->getMessage());
            self::assertStringNotContainsString('#frag', $e->getMessage());
        }
    }

    public function testStrictDnsResolutionUsesInjectedResolver(): void
    {
        $validator = new HttpSecurityValidator(static fn(string $host): array => [], strictDnsResolution: true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("host 'api.example.test' could not be resolved under strict_dns_resolution");

        $validator->validateHttpEndpoint(
            endpointName: 'base_uri',
            uri: 'https://api.example.test',
        );
    }

    public function testNormalizeHostAllowlistNormalizesCaseAndDropsEmptyEntries(): void
    {
        self::assertSame(
            ['api.example.test', 'auth.example.test'],
            HttpSecurityValidator::normalizeHostAllowlist(['API.EXAMPLE.TEST', '', 'auth.example.test'], 'profiles')
        );
    }

    public function testNormalizeHostAllowlistRejectsWhitespaceAndControlChars(): void
    {
        try {
            HttpSecurityValidator::normalizeHostAllowlist([' api.example.test'], 'profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('leading/trailing whitespace', $e->getMessage());
        }

        try {
            HttpSecurityValidator::normalizeHostAllowlist(["api.example\n.test"], 'profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('contains control characters', $e->getMessage());
            self::assertStringContainsString('api.example\\n.test', $e->getMessage());
        }
    }
}

<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpSecurityValidator;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpSecurityValidatorTest extends TestCase
{
    public function testMalformedResolverResultCannotBecomeAnEmptyIpList(): void
    {
        $validator = new HttpSecurityValidator(static fn() => false);
        $this->expectException(\TypeError::class);
        $validator->validateHttpEndpoint('profiles', 'base_uri', 'https://api.example.test', false, false, []);
    }

    public function testResolverMayReturnSparseKeysButAllAddressesAreChecked(): void
    {
        $ips = [2 => ' 8.8.8.8 ', 5 => '8.8.8.8', 9 => '2001:4860:4860::8888'];
        $validator = new HttpSecurityValidator(static fn(string $host): array => $ips);
        $endpoint = ['profiles', 'base_uri', 'https://api.example.test', false, true, []];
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
                clientName: 'profiles',
                endpointName: 'base_uri',
                uri: 'ftp://user:pass@api.example.test/path?token=secret#frag',
                allowPrivateNetwork: false,
                strictDnsResolution: false,
                hostAllowlist: []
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
        $validator = new HttpSecurityValidator(static fn(string $host): array => []);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("host 'api.example.test' could not be resolved under strict_dns_resolution");

        $validator->validateHttpEndpoint(
            clientName: 'profiles',
            endpointName: 'base_uri',
            uri: 'https://api.example.test',
            allowPrivateNetwork: false,
            strictDnsResolution: true,
            hostAllowlist: []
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

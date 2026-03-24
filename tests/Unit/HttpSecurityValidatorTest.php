<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpSecurityValidator;
use PHPUnit\Framework\TestCase;

final class HttpSecurityValidatorTest extends TestCase
{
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
        $validator = new HttpSecurityValidator();

        self::assertSame(
            ['api.example.test', 'auth.example.test'],
            $validator->normalizeHostAllowlist(['API.EXAMPLE.TEST', '', 'auth.example.test'], 'profiles')
        );
    }

    public function testNormalizeHostAllowlistRejectsWhitespaceAndControlChars(): void
    {
        $validator = new HttpSecurityValidator();

        try {
            $validator->normalizeHostAllowlist([' api.example.test'], 'profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('leading/trailing whitespace', $e->getMessage());
        }

        try {
            $validator->normalizeHostAllowlist(["api.example\n.test"], 'profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('contains control characters', $e->getMessage());
            self::assertStringContainsString('api.example\\n.test', $e->getMessage());
        }
    }
}

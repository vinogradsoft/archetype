<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpClientPolicy;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpClientPolicyTest extends TestCase
{
    public function testProductionPolicyAcceptsStrictProfile(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
            ],
        ];

        self::assertTrue(HttpClientPolicy::isProductionSafe($cfg));
        HttpClientPolicy::assertProductionSafe($cfg, 'profiles');
        self::assertNull(HttpClientPolicy::productionViolation($cfg));
    }

    public function testProductionPolicyRejectsMissingStrictDns(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'host_allowlist' => ['api.example.com'],
        ];

        self::assertFalse(HttpClientPolicy::isProductionSafe($cfg));
        self::assertSame(
            'strict_dns_resolution must be enabled in production',
            HttpClientPolicy::productionViolation($cfg)
        );
    }

    public function testProductionPolicyRejectsPrivateNetworkOverride(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'allow_private_network' => true,
            'host_allowlist' => ['api.example.com'],
        ];

        self::assertSame(
            'allow_private_network must be disabled in production',
            HttpClientPolicy::productionViolation($cfg)
        );
    }

    public function testProductionPolicyRejectsMissingHostAllowlist(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
        ];

        self::assertSame(
            'host_allowlist must be configured (non-empty) in production',
            HttpClientPolicy::productionViolation($cfg)
        );
    }

    public function testProductionPolicyRejectsInsecureUriSchemes(): void
    {
        $baseCfg = [
            'base_uri' => 'http://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
        ];
        self::assertSame(
            'base_uri must be absolute https URI in production',
            HttpClientPolicy::productionViolation($baseCfg)
        );

        $oauthCfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'http://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
            ],
        ];
        self::assertSame(
            'oauth.token_url must be absolute https URI in production',
            HttpClientPolicy::productionViolation($oauthCfg)
        );
    }

    public function testProductionPolicyRejectsOauthErrorBodyOverride(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strictDnsResolution' => true,
            'host_allowlist' => 'api.example.com,auth.example.com',
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
                'include_error_body_in_exception' => true,
            ],
        ];

        self::assertSame(
            'oauth.include_error_body_in_exception must be disabled in production',
            HttpClientPolicy::productionViolation($cfg)
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe production HTTP client policy (profiles)');
        HttpClientPolicy::assertProductionSafe($cfg, 'profiles');
    }

    public function testProductionPolicyRejectsHostAllowlistMismatch(): void
    {
        $baseMismatch = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['auth.example.com'],
        ];
        self::assertSame(
            "base_uri host 'api.example.com' must be listed in host_allowlist",
            HttpClientPolicy::productionViolation($baseMismatch)
        );

        $oauthMismatch = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
            ],
        ];
        self::assertSame(
            "oauth.token_url host 'auth.example.com' must be listed in host_allowlist",
            HttpClientPolicy::productionViolation($oauthMismatch)
        );
    }

    public function testProductionPolicyRejectsInvalidHostAllowlistEntries(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', '*'],
        ];

        self::assertSame(
            "host_allowlist contains invalid host '*'",
            HttpClientPolicy::productionViolation($cfg)
        );
    }

    public function testProductionPolicyRejectsNonCanonicalHostAllowlistEntries(): void
    {
        $arrayWhitespace = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', ' auth.example.com'],
        ];
        self::assertSame(
            'host_allowlist entries must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($arrayWhitespace)
        );

        $csvWhitespace = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => 'api.example.com, auth.example.com',
        ];
        self::assertSame(
            'host_allowlist entries must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($csvWhitespace)
        );

        $arrayControlChars = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ["api.example.com", "auth.\0example.com"],
        ];
        self::assertSame(
            'host_allowlist entries must not contain control characters in production',
            HttpClientPolicy::productionViolation($arrayControlChars)
        );

        $arrayNonString = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 100],
        ];
        self::assertSame(
            'host_allowlist must contain only strings in production',
            HttpClientPolicy::productionViolation($arrayNonString)
        );
    }

    public function testProductionPolicyAcceptsHostAllowlistCaseInsensitiveEntries(): void
    {
        $cfg = [
            'base_uri' => 'https://API.EXAMPLE.COM',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['API.EXAMPLE.COM', 'AUTH.EXAMPLE.COM'],
            'oauth' => [
                'token_url' => 'https://AUTH.EXAMPLE.COM/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
            ],
        ];

        self::assertNull(HttpClientPolicy::productionViolation($cfg));
        self::assertTrue(HttpClientPolicy::isProductionSafe($cfg));
    }

    public function testProductionPolicyRejectsMalformedBooleanFlags(): void
    {
        $strictDnsMalformed = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => 'maybe',
            'host_allowlist' => ['api.example.com'],
        ];
        self::assertSame(
            'strict_dns_resolution must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)',
            HttpClientPolicy::productionViolation($strictDnsMalformed)
        );

        $privateNetworkMalformed = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'allow_private_network' => ['unexpected' => true],
            'host_allowlist' => ['api.example.com'],
        ];
        self::assertSame(
            'allow_private_network must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)',
            HttpClientPolicy::productionViolation($privateNetworkMalformed)
        );

        $oauthMalformed = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
                'include_error_body_in_exception' => 'maybe',
            ],
        ];
        self::assertSame(
            'oauth.include_error_body_in_exception must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)',
            HttpClientPolicy::productionViolation($oauthMalformed)
        );
    }

    public function testProductionPolicyRejectsNonCanonicalUriShapes(): void
    {
        $baseUriWhitespace = [
            'base_uri' => ' https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
        ];
        self::assertSame(
            'base_uri must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($baseUriWhitespace)
        );

        $oauthTokenControlChars = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => "https://auth.example.com/oauth/token\n",
                'client_id' => 'id',
                'client_secret' => 'secret',
            ],
        ];
        self::assertSame(
            'oauth.token_url must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($oauthTokenControlChars)
        );
    }

    public function testProductionPolicyRejectsMalformedOauthConfigShape(): void
    {
        $oauthNotArray = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => 'invalid',
        ];
        self::assertSame(
            'oauth must be object/array when provided',
            HttpClientPolicy::productionViolation($oauthNotArray)
        );

        $missingClientId = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_secret' => 'secret',
            ],
        ];
        self::assertSame(
            'oauth.client_id is required',
            HttpClientPolicy::productionViolation($missingClientId)
        );

        $secretWhitespace = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => ' secret',
            ],
        ];
        self::assertSame(
            'oauth.client_secret must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($secretWhitespace)
        );

        $extraFormMalformed = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com', 'auth.example.com'],
            'oauth' => [
                'token_url' => 'https://auth.example.com/oauth/token',
                'client_id' => 'id',
                'client_secret' => 'secret',
                'extra_form' => 'scope=profiles.read',
            ],
        ];
        self::assertSame(
            'oauth.extra_form must be array when provided',
            HttpClientPolicy::productionViolation($extraFormMalformed)
        );
    }

    public function testProductionPolicyRejectsMalformedHeadersShape(): void
    {
        $headersNotArray = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => 'X-Test: ok',
        ];
        self::assertSame(
            'headers must be array when provided',
            HttpClientPolicy::productionViolation($headersNotArray)
        );

        self::assertSame(
            'headers must not contain empty header names',
            HttpClientPolicy::productionViolation(['headers' => ['' => 'ok']] + $headersNotArray),
        );

        $headersNonStringName = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => [0 => 'ok'],
        ];
        self::assertSame(
            'headers must use string header names',
            HttpClientPolicy::productionViolation($headersNonStringName)
        );

        $headersInvalidName = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => ['Bad Header' => 'ok'],
        ];
        self::assertSame(
            "headers contains invalid header name 'Bad Header'",
            HttpClientPolicy::productionViolation($headersInvalidName)
        );

        $headersWhitespaceName = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => [' X-Test' => 'ok'],
        ];
        self::assertSame(
            'headers names must not contain leading/trailing whitespace in production',
            HttpClientPolicy::productionViolation($headersWhitespaceName)
        );

        $headersNonScalarValue = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => ['X-Test' => ['nested' => true]],
        ];
        self::assertSame(
            'headers.X-Test must be scalar',
            HttpClientPolicy::productionViolation($headersNonScalarValue)
        );

        $headersControlValue = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
            'headers' => ['X-Test' => "ok\r\nInjected: true"],
        ];
        self::assertSame(
            'headers.X-Test contains forbidden characters',
            HttpClientPolicy::productionViolation($headersControlValue)
        );
    }

    public function testProductionPolicyRejectsInvalidClientContextLabels(): void
    {
        $cfg = [
            'base_uri' => 'https://api.example.com',
            'strict_dns_resolution' => true,
            'host_allowlist' => ['api.example.com'],
        ];

        HttpClientPolicy::assertProductionSafe($cfg, str_repeat('x', 128));
        $invalid = [
            '',
            ' profiles',
            'profiles ',
            "profiles\nprod",
            str_repeat('x', 129),
        ];

        foreach ($invalid as $label) {
            try {
                HttpClientPolicy::assertProductionSafe($cfg, $label);
                self::fail("Expected invalid client context '{$label}' to be rejected");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Invalid http client policy context', $e->getMessage());
            }
        }
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Database;

use Archetype\Policy\PolicyLabel;

final class HttpClientPolicy
{
    /**
     * @param array<string,mixed> $httpCfg
     */
    public static function assertProductionSafe(array $httpCfg, string $clientName = 'default'): void
    {
        PolicyLabel::validate($clientName, 'http client policy context');

        $violation = self::productionViolation($httpCfg);
        if ($violation === null) {
            return;
        }

        throw new \RuntimeException(sprintf(
            'Unsafe production HTTP client policy (%s): %s',
            $clientName,
            $violation
        ));
    }

    /**
     * @param array<string,mixed> $httpCfg
     */
    public static function isProductionSafe(array $httpCfg): bool
    {
        return self::productionViolation($httpCfg) === null;
    }

    /**
     * @param array<string,mixed> $httpCfg
     */
    public static function productionViolation(array $httpCfg): ?string
    {
        try {
            return self::checkProduction($httpCfg);
        } catch (InvalidHttpInput $error) {
            return $error->violation;
        }
    }

    /** @param array<string,mixed> $httpCfg */
    private static function checkProduction(array $httpCfg): ?string
    {
        $baseUri = HttpSecurityValidator::requiredString($httpCfg['base_uri'] ?? null, 'base_uri');
        $baseHost = self::httpsHost($baseUri);
        if ($baseHost === null) {
            return 'base_uri must be absolute https URI in production';
        }

        HttpClientFactory::responseLimit($httpCfg);
        HttpHeaders::normalize($httpCfg['headers'] ?? []);

        if (HttpSecurityValidator::flag($httpCfg['allow_private_network'] ?? null, 'allow_private_network')) {
            return 'allow_private_network must be disabled in production';
        }

        if (!HttpSecurityValidator::strictDnsResolution($httpCfg)) {
            return 'strict_dns_resolution must be enabled in production';
        }

        $allowlist = HttpSecurityValidator::normalizeHostAllowlist($httpCfg['host_allowlist'] ?? []);
        if ($allowlist === []) {
            return 'host_allowlist must be configured (non-empty) in production';
        }

        $violation = self::hostViolation('base_uri', $baseHost, $allowlist);
        if ($violation !== null) {
            return $violation;
        }

        if (isset($httpCfg['transport']) || isset($httpCfg['http_client'])) {
            HttpClientFactory::transport($httpCfg, requirePinning: true);
        }
        if (!isset($httpCfg['oauth'])) {
            return null;
        }

        $oauth = HttpSecurityValidator::oauth($httpCfg['oauth']);
        HttpSecurityValidator::requiredString($oauth['client_id'] ?? null, 'oauth.client_id');
        HttpSecurityValidator::requiredString($oauth['client_secret'] ?? null, 'oauth.client_secret');
        HttpSecurityValidator::oauthExtraForm($oauth);

        $tokenUrl = HttpSecurityValidator::requiredString($oauth['token_url'] ?? null, 'oauth.token_url');
        $tokenHost = self::httpsHost($tokenUrl);
        if ($tokenHost === null) {
            return 'oauth.token_url must be absolute https URI in production';
        }
        $violation = self::hostViolation('oauth.token_url', $tokenHost, $allowlist);
        if ($violation !== null) {
            return $violation;
        }

        $includeErrorBody = HttpSecurityValidator::flag(
            $oauth['include_error_body_in_exception'] ?? null, 'oauth.include_error_body_in_exception',
        );
        if ($includeErrorBody) {
            return 'oauth.include_error_body_in_exception must be disabled in production';
        }

        return null;
    }

    private static function httpsHost(string $uri): ?string
    {
        $parts = parse_url($uri);
        return isset($parts['host']) && strtolower($parts['scheme'] ?? '') === 'https'
            ? strtolower($parts['host'])
            : null;
    }

    /** @param list<string> $allowlist */
    private static function hostViolation(string $field, string $host, array $allowlist): ?string
    {
        if (!HttpSecurityValidator::isValidHost($host)) {
            return "{$field} must include valid host";
        }
        if (!in_array($host, $allowlist, true)) {
            $label = ExceptionMessageSanitizer::policyLabel($host);
            return "{$field} host '{$label}' must be listed in host_allowlist";
        }
        return null;
    }
}

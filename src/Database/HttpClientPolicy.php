<?php
declare(strict_types=1);

namespace Archetype\Database;

final class HttpClientPolicy
{
    /**
     * @param array<string,mixed> $httpCfg
     */
    public static function assertProductionSafe(array $httpCfg, string $clientName = 'default'): void
    {
        $clientName = self::validateClientLabel($clientName);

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
        $baseUriRaw = $httpCfg['base_uri'] ?? null;
        $baseUriShapeViolation = self::uriShapeViolation($baseUriRaw, 'base_uri');
        if ($baseUriShapeViolation !== null) {
            return $baseUriShapeViolation;
        }
        $baseUri = (string)$baseUriRaw;
        if (!self::isHttpsAbsoluteUri($baseUri)) {
            return 'base_uri must be absolute https URI in production';
        }

        $headersShapeViolation = self::headersShapeViolation($httpCfg['headers'] ?? []);
        if ($headersShapeViolation !== null) {
            return $headersShapeViolation;
        }

        $allowPrivateNetwork = self::parseStrictBool($httpCfg['allow_private_network'] ?? false);
        if ($allowPrivateNetwork === null) {
            return self::strictBoolViolationMessage('allow_private_network');
        }
        if ($allowPrivateNetwork) {
            return 'allow_private_network must be disabled in production';
        }

        $strictDns = self::parseStrictBool(
            $httpCfg['strict_dns_resolution'] ?? $httpCfg['strictDnsResolution'] ?? false
        );
        if ($strictDns === null) {
            return self::strictBoolViolationMessage('strict_dns_resolution');
        }
        if (!$strictDns) {
            return 'strict_dns_resolution must be enabled in production';
        }

        $hostAllowlistRaw = $httpCfg['host_allowlist'] ?? [];
        $allowlistShapeViolation = self::hostAllowlistShapeViolation($hostAllowlistRaw);
        if ($allowlistShapeViolation !== null) {
            return $allowlistShapeViolation;
        }

        $allowlist = self::normalizeHostAllowlist($hostAllowlistRaw);
        if ($allowlist === null) {
            return 'host_allowlist must be array<string> or comma-separated string';
        }
        if ($allowlist === []) {
            return 'host_allowlist must be configured (non-empty) in production';
        }
        $allowlistViolation = self::allowlistViolation($allowlist);
        if ($allowlistViolation !== null) {
            return $allowlistViolation;
        }

        $baseHost = self::extractHost($baseUri);
        if ($baseHost === null) {
            return 'base_uri must include valid host';
        }
        if (!in_array($baseHost, $allowlist, true)) {
            return "base_uri host '{$baseHost}' must be listed in host_allowlist";
        }

        if (!isset($httpCfg['oauth'])) {
            return null;
        }

        if (!is_array($httpCfg['oauth'])) {
            return 'oauth must be object/array when provided';
        }

        $oauth = $httpCfg['oauth'];
        $clientIdShapeViolation = self::configStringShapeViolation($oauth['client_id'] ?? null, 'oauth.client_id');
        if ($clientIdShapeViolation !== null) {
            return $clientIdShapeViolation;
        }
        $clientSecretShapeViolation = self::configStringShapeViolation($oauth['client_secret'] ?? null, 'oauth.client_secret');
        if ($clientSecretShapeViolation !== null) {
            return $clientSecretShapeViolation;
        }
        if (!self::isArrayOrNull($oauth['extra_form'] ?? null)) {
            return 'oauth.extra_form must be array when provided';
        }

        $tokenUrlRaw = $oauth['token_url'] ?? null;
        $tokenUrlShapeViolation = self::uriShapeViolation($tokenUrlRaw, 'oauth.token_url');
        if ($tokenUrlShapeViolation !== null) {
            return $tokenUrlShapeViolation;
        }
        $tokenUrl = (string)$tokenUrlRaw;
        if (!self::isHttpsAbsoluteUri($tokenUrl)) {
            return 'oauth.token_url must be absolute https URI in production';
        }
        $tokenHost = self::extractHost($tokenUrl);
        if ($tokenHost === null) {
            return 'oauth.token_url must include valid host';
        }
        if (!in_array($tokenHost, $allowlist, true)) {
            return "oauth.token_url host '{$tokenHost}' must be listed in host_allowlist";
        }

        $includeErrorBody = self::parseStrictBool(
            $oauth['include_error_body_in_exception'] ?? false
        );
        if ($includeErrorBody === null) {
            return self::strictBoolViolationMessage('oauth.include_error_body_in_exception');
        }
        if ($includeErrorBody) {
            return 'oauth.include_error_body_in_exception must be disabled in production';
        }

        return null;
    }

    private static function isHttpsAbsoluteUri(string $uri): bool
    {
        $parts = parse_url($uri);
        if (!is_array($parts)) {
            return false;
        }
        if (!isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        return strtolower((string)$parts['scheme']) === 'https';
    }

    private static function uriShapeViolation(mixed $raw, string $path): ?string
    {
        return self::configStringShapeViolation($raw, $path);
    }

    private static function configStringShapeViolation(mixed $raw, string $path): ?string
    {
        if (!is_string($raw)) {
            return "{$path} is required";
        }
        if ($raw === '') {
            return "{$path} is required";
        }
        if ($raw !== trim($raw)) {
            return "{$path} must not contain leading/trailing whitespace in production";
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            return "{$path} contains control characters in production";
        }

        return null;
    }

    private static function headersShapeViolation(mixed $raw): ?string
    {
        if (!is_array($raw)) {
            return 'headers must be array when provided';
        }

        foreach ($raw as $name => $value) {
            if (!is_string($name)) {
                return 'headers must use string header names';
            }
            if ($name === '') {
                return 'headers must not contain empty header names';
            }
            if ($name !== trim($name)) {
                return 'headers names must not contain leading/trailing whitespace in production';
            }
            if (preg_match('/^[!#$%&*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1) {
                $safeName = self::sanitizeOneLine($name);
                return "headers contains invalid header name '{$safeName}'";
            }
            if (!is_scalar($value) && $value !== null) {
                return "headers.{$name} must be scalar";
            }
            if (preg_match('/[\r\n\x00]/', (string)$value) === 1) {
                return "headers.{$name} contains forbidden characters";
            }
        }

        return null;
    }

    private static function isArrayOrNull(mixed $value): bool
    {
        return $value === null || is_array($value);
    }

    private static function sanitizeOneLine(string $value, int $maxLen = 128): string
    {
        $value = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $value);
        $value = preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        if (strlen($value) > $maxLen) {
            return substr($value, 0, $maxLen) . '...';
        }

        return $value;
    }

    private static function extractHost(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (!is_array($parts)) {
            return null;
        }

        $host = strtolower(trim((string)($parts['host'] ?? '')));
        if ($host === '') {
            return null;
        }
        if (!self::isValidHost($host)) {
            return null;
        }

        return $host;
    }

    /**
     * @param list<string> $allowlist
     */
    private static function allowlistViolation(array $allowlist): ?string
    {
        foreach ($allowlist as $value) {
            $host = strtolower($value);
            if ($host === '') {
                continue;
            }
            if (!self::isValidHost($host)) {
                return "host_allowlist contains invalid host '{$value}'";
            }
        }
        return null;
    }

    private static function isValidHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match('/^[a-z0-9.-]+$/', $host) === 1;
    }

    /**
     * @param mixed $raw
     * @return list<string>|null
     */
    private static function normalizeHostAllowlist(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $normalized = [];
            foreach (explode(',', $raw) as $value) {
                if ($value !== '') {
                    $normalized[strtolower($value)] = true;
                }
            }
            return array_keys($normalized);
        }
        if (is_array($raw)) {
            $normalized = [];
            foreach ($raw as $value) {
                if (!is_string($value)) {
                    return null;
                }
                if ($value !== '') {
                    $normalized[strtolower($value)] = true;
                }
            }
            return array_keys($normalized);
        }

        return null;
    }

    private static function hostAllowlistShapeViolation(mixed $raw): ?string
    {
        $items = null;
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return 'host_allowlist must be array<string> or comma-separated string';
        }

        foreach ($items as $value) {
            if (!is_string($value)) {
                return 'host_allowlist must contain only strings in production';
            }
            if ($value === '') {
                continue;
            }
            if ($value !== trim($value)) {
                return 'host_allowlist entries must not contain leading/trailing whitespace in production';
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return 'host_allowlist entries must not contain control characters in production';
            }
        }

        return null;
    }

    private static function strictBoolViolationMessage(string $path): string
    {
        return "{$path} must be boolean or boolean-like string (1,0,true,false,yes,no,on,off)";
    }

    private static function parseStrictBool(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $flag = strtolower(trim($raw));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            if ($raw == 1) {
                return true;
            }
            if ($raw == 0) {
                return false;
            }
            return null;
        }
        if ($raw === null) {
            return false;
        }

        return null;
    }

    private static function validateClientLabel(string $label): string
    {
        if ($label === '') {
            throw new \RuntimeException(
                'Invalid http client policy context: must be non-empty printable label'
            );
        }
        if ($label !== trim($label)) {
            throw new \RuntimeException(
                'Invalid http client policy context: leading/trailing whitespace is not allowed'
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
            throw new \RuntimeException(
                'Invalid http client policy context: control characters are not allowed'
            );
        }
        if (strlen($label) > 128) {
            throw new \RuntimeException(
                'Invalid http client policy context: length must be <= 128'
            );
        }

        return $label;
    }
}

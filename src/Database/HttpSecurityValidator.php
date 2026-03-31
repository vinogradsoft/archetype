<?php
declare(strict_types=1);

namespace Archetype\Database;

final class HttpSecurityValidator
{
    /** @var null|callable(string):array<int,string> */
    private $dnsResolver;

    public function __construct(?callable $dnsResolver = null)
    {
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * Validates an HTTP endpoint URI and returns validated resolved IPs (pinning material).
     *
     * @param list<string> $hostAllowlist
     * @return list<string> Validated resolved IPs for CURLOPT_RESOLVE pinning.
     *                      Empty when pinning is not applicable (allow_private_network, IP literal, unresolved non-strict).
     */
    public function validateHttpEndpoint(
        string $clientName,
        string $endpointName,
        string $uri,
        bool $allowPrivateNetwork,
        bool $strictDnsResolution,
        array $hostAllowlist
    ): array {
        $parts = parse_url($uri);
        $safeUri = ExceptionMessageSanitizer::redactUriForExceptionMessage($uri);
        if (!is_array($parts)) {
            throw new \RuntimeException("Http client '{$clientName}' {$endpointName} is invalid URI: {$safeUri}");
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \RuntimeException("Http client '{$clientName}' {$endpointName} must be absolute http(s) URI: {$safeUri}");
        }
        if (!$this->isValidHost($host)) {
            $safeHost = ExceptionMessageSanitizer::sanitizeOneLine($host);
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$safeHost}' is invalid"
            );
        }

        if ($hostAllowlist !== [] && !in_array($host, $hostAllowlist, true)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$host}' is not in host_allowlist"
            );
        }

        return $this->resolveValidatedIps(
            host: $host,
            allowPrivateNetwork: $allowPrivateNetwork,
            strictDnsResolution: $strictDnsResolution,
            clientName: $clientName,
            endpointName: $endpointName,
        );
    }

    /**
     * Resolves DNS for a host, validates IPs, returns validated IPs for CURLOPT_RESOLVE pinning.
     *
     * Single owner of: DNS resolution → IP classification → pinning material.
     *
     * @return list<string> Validated resolved IPs. Empty when pinning is not applicable:
     *                      - allow_private_network=true: no pinning, cURL resolves freely
     *                      - IP literal host: no DNS to rebind
     *                      - strict_dns_resolution=false + unresolved: preserves current non-strict semantics,
     *                        cURL resolves freely
     */
    public function resolveValidatedIps(
        string $host,
        bool $allowPrivateNetwork,
        bool $strictDnsResolution,
        string $clientName,
        string $endpointName,
    ): array {
        if ($allowPrivateNetwork) {
            return [];
        }

        if ($this->isLoopbackHost($host) || $this->isPrivateOrReservedIpHost($host)) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} points to private/reserved IP '{$host}'. " .
                "Set allow_private_network=true explicitly if this is intended."
            );
        }

        $resolvedIps = $this->resolveHostIps($host);
        if ($strictDnsResolution && filter_var($host, FILTER_VALIDATE_IP) === false && $resolvedIps === []) {
            throw new \RuntimeException(
                "Http client '{$clientName}' {$endpointName} host '{$host}' could not be resolved under strict_dns_resolution"
            );
        }

        foreach ($resolvedIps as $resolvedIp) {
            if ($this->isLoopbackHost($resolvedIp) || $this->isPrivateOrReservedIpHost($resolvedIp)) {
                throw new \RuntimeException(
                    "Http client '{$clientName}' {$endpointName} host '{$host}' resolves to private/reserved IP '{$resolvedIp}'. " .
                    "Set allow_private_network=true explicitly if this is intended."
                );
            }
        }

        return $resolvedIps;
    }

    /**
     * @return list<string>
     */
    public function normalizeHostAllowlist(mixed $raw, string $clientName): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            throw new \RuntimeException("Http client '{$clientName}' host_allowlist must be array<string> or comma-separated string");
        }

        $allowlist = [];
        foreach ($raw as $value) {
            if (!is_string($value)) {
                throw new \RuntimeException("Http client '{$clientName}' host_allowlist must contain only strings");
            }
            if ($value === '') {
                continue;
            }
            if ($value !== trim($value)) {
                throw new \RuntimeException(
                    "Http client '{$clientName}' host_allowlist entries must not contain leading/trailing whitespace"
                );
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $safeValue = ExceptionMessageSanitizer::sanitizeOneLine($value);
                throw new \RuntimeException(
                    "Http client '{$clientName}' host_allowlist entry '{$safeValue}' contains control characters"
                );
            }
            $host = strtolower($value);
            if (!$this->isValidHost($host)) {
                $safeValue = ExceptionMessageSanitizer::sanitizeOneLine($value);
                throw new \RuntimeException("Http client '{$clientName}' host_allowlist contains invalid host '{$safeValue}'");
            }
            $allowlist[$host] = true;
        }

        return array_keys($allowlist);
    }

    private function isValidHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match('/^[a-z0-9.-]+$/', $host) === 1;
    }

    private function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost' || $host === '::1') {
            return true;
        }
        return preg_match('/^127(?:\.\d{1,3}){3}$/', $host) === 1;
    }

    private function isPrivateOrReservedIpHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($this->isLoopbackHost($host)) {
            return false;
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [strtolower($host)];
        }

        $numericIpv4 = $this->resolveNonCanonicalIpv4Host($host);
        if ($numericIpv4 !== null) {
            return [$numericIpv4];
        }

        $resolved = [];
        if ($this->dnsResolver !== null) {
            $resolved = (array)($this->dnsResolver)($host);
            return $this->normalizeResolvedIps($resolved);
        }

        $aRecords = gethostbynamel($host);
        if (is_array($aRecords)) {
            $resolved = [...$resolved, ...$aRecords];
        }

        if (function_exists('dns_get_record')) {
            $dnsA = @dns_get_record($host, DNS_A);
            if (is_array($dnsA)) {
                foreach ($dnsA as $record) {
                    $ip = $record['ip'] ?? null;
                    if (is_string($ip) && $ip !== '') {
                        $resolved[] = $ip;
                    }
                }
            }

            $dnsAaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($dnsAaaa)) {
                foreach ($dnsAaaa as $record) {
                    $ipv6 = $record['ipv6'] ?? null;
                    if (is_string($ipv6) && $ipv6 !== '') {
                        $resolved[] = $ipv6;
                    }
                }
            }
        }

        return $this->normalizeResolvedIps($resolved);
    }

    private function resolveNonCanonicalIpv4Host(string $host): ?string
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        if (preg_match('/^[0-9a-fx.]+$/', $host) !== 1) {
            return null;
        }

        $parts = explode('.', $host);
        $count = count($parts);
        if ($count > 4) {
            return null;
        }

        $values = [];
        foreach ($parts as $part) {
            $value = $this->parseIpv4NumericPart($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        $ipLong = null;
        if ($count === 1) {
            $ipLong = $values[0];
        } elseif ($count === 2) {
            if ($values[0] > 0xFF || $values[1] > 0xFFFFFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | $values[1];
        } elseif ($count === 3) {
            if ($values[0] > 0xFF || $values[1] > 0xFF || $values[2] > 0xFFFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | ($values[1] << 16) | $values[2];
        } else {
            if ($values[0] > 0xFF || $values[1] > 0xFF || $values[2] > 0xFF || $values[3] > 0xFF) {
                return null;
            }
            $ipLong = ($values[0] << 24) | ($values[1] << 16) | ($values[2] << 8) | $values[3];
        }

        $a = (int)(($ipLong >> 24) & 0xFF);
        $b = (int)(($ipLong >> 16) & 0xFF);
        $c = (int)(($ipLong >> 8) & 0xFF);
        $d = (int)($ipLong & 0xFF);
        return "{$a}.{$b}.{$c}.{$d}";
    }

    private function parseIpv4NumericPart(string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }

        $base = 10;
        $digits = $raw;
        if (str_starts_with($raw, '0x')) {
            $base = 16;
            $digits = substr($raw, 2);
            if ($digits === '' || preg_match('/^[0-9a-f]+$/', $digits) !== 1) {
                return null;
            }
        } elseif (strlen($raw) > 1 && $raw[0] === '0') {
            $base = 8;
            $digits = substr($raw, 1);
            if ($digits === '' || preg_match('/^[0-7]+$/', $digits) !== 1) {
                return null;
            }
        } else {
            if (preg_match('/^[0-9]+$/', $raw) !== 1) {
                return null;
            }
        }

        $value = 0;
        $len = strlen($digits);
        for ($i = 0; $i < $len; $i++) {
            $char = $digits[$i];
            if ($char >= '0' && $char <= '9') {
                $digit = ord($char) - ord('0');
            } else {
                $digit = ord($char) - ord('a') + 10;
            }
            if ($digit < 0 || $digit >= $base) {
                return null;
            }
            if ($value > intdiv((0xFFFFFFFF - $digit), $base)) {
                return null;
            }
            $value = ($value * $base) + $digit;
        }

        return $value;
    }

    /**
     * @param list<string> $ips
     * @return list<string>
     */
    private function normalizeResolvedIps(array $ips): array
    {
        $out = [];
        foreach ($ips as $ip) {
            $normalized = strtolower(trim((string)$ip));
            if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            $out[$normalized] = true;
        }
        return array_keys($out);
    }
}

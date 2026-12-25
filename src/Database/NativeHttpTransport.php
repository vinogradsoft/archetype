<?php
declare(strict_types=1);

namespace Archetype\Database;

final class NativeHttpTransport implements HttpTransportInterface
{
    /**
     * @var \Closure(string,array<int,mixed>):int
     */
    private \Closure $curlPerformer;

    /**
     * @param null|callable(string,array<int,mixed>):int $curlPerformer
     *        Pass response chunks to CURLOPT_WRITEFUNCTION and return only the HTTP status.
     */
    public function __construct(?callable $curlPerformer = null)
    {
        $this->curlPerformer = $curlPerformer !== null
            ? \Closure::fromCallable($curlPerformer)
            : $this->performCurlRequest(...);
    }

    #[\Override]
    public function supportsIpPinning(): bool
    {
        return true;
    }

    #[\Override]
    public function postJson(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] string $jsonBody,
        float $timeoutSeconds,
        ?array $pinnedIps = null,
        int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES,
    ): HttpTransportResponse {
        return $this->request(
            uri: $uri,
            headers: $headers,
            body: $jsonBody,
            timeoutSeconds: $timeoutSeconds,
            pinnedIps: $pinnedIps,
            maxResponseBytes: $maxResponseBytes,
        );
    }

    #[\Override]
    public function postForm(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] array $formParams,
        float $timeoutSeconds,
        ?array $pinnedIps = null,
        int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES,
    ): HttpTransportResponse {
        return $this->request(
            uri: $uri,
            headers: $headers,
            body: http_build_query($formParams, '', '&', PHP_QUERY_RFC3986),
            timeoutSeconds: $timeoutSeconds,
            pinnedIps: $pinnedIps,
            maxResponseBytes: $maxResponseBytes,
        );
    }

    /**
     * @param array<string,string> $headers
     * @param list<string>|null $pinnedIps
     */
    private function request(
        #[\SensitiveParameter] string $uri,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] string $body,
        float $timeoutSeconds,
        ?array $pinnedIps,
        int $maxResponseBytes,
    ): HttpTransportResponse {
        HttpTransportResponse::requireLimit($maxResponseBytes);
        $endpoint = HttpSecurityValidator::transportEndpoint($uri, 'native');
        $options = $this->buildCurlOptions($headers, $body, $timeoutSeconds);
        if ($pinnedIps !== null) {
            // A proxy could resolve the hostname independently of CURLOPT_RESOLVE.
            $options[CURLOPT_PROXY] = '';
            $host = strtolower($endpoint['host']);
            $port = $endpoint['port'] ?? (strtolower($endpoint['scheme']) === 'https' ? 443 : 80);
            $options[CURLOPT_RESOLVE] = [self::resolveEntry($host, $port, $pinnedIps)];
        }

        $response = '';
        $options[CURLOPT_WRITEFUNCTION] = static function (mixed $handle, string $chunk) use (&$response, $maxResponseBytes): int {
            $length = strlen($chunk);
            if ($response === null || $length > $maxResponseBytes - strlen($response)) {
                // Release the partial body. A short write stops libcurl with CURLE_WRITE_ERROR.
                $response = null;
                return 0;
            }
            $response .= $chunk;
            return $length;
        };

        try {
            $status = ($this->curlPerformer)($uri, $options);
            if ($response !== null) {
                return new HttpTransportResponse($status, $response);
            }
        } catch (\Throwable $error) {
            if ($response !== null) {
                HttpResponseTooLarge::rethrowIfPresent($error);
                throw new \RuntimeException(ExceptionMessageSanitizer::transportError($error->getMessage(), $uri));
            }
        }
        throw new HttpResponseTooLarge($maxResponseBytes);
    }

    /**
     * @param array<string,string> $headers
     * @return array<int,mixed>
     */
    private function buildCurlOptions(array $headers, string $body, float $timeoutSeconds): array
    {
        $timeoutMs = max(1, (int)ceil($timeoutSeconds * 1000));
        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . HttpHeaders::value($name, $value);
        }

        $options = [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_FAILONERROR => false,
            CURLOPT_HEADER => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        $protocolMask = 0;
        if (defined('CURLPROTO_HTTP')) {
            $protocolMask |= CURLPROTO_HTTP;
        }
        if (defined('CURLPROTO_HTTPS')) {
            $protocolMask |= CURLPROTO_HTTPS;
        }
        if ($protocolMask !== 0 && defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = $protocolMask;
        }
        if ($protocolMask !== 0 && defined('CURLOPT_REDIR_PROTOCOLS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = $protocolMask;
        }

        return $options;
    }

    /** @param list<string> $ips */
    private static function resolveEntry(string $host, int $port, array $ips): string
    {
        if ($ips === [] || !HttpSecurityValidator::isValidHost($host)
            || (filter_var($host, FILTER_VALIDATE_IP) !== false && $ips !== [$host])) {
            throw new InvalidHttpInput('Invalid pinned HTTP destination', 'invalid pinned HTTP destination');
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new InvalidHttpInput('Invalid pinned HTTP address', 'invalid pinned HTTP address');
            }
        }
        return $host . ':' . $port . ':' . implode(',', $ips);
    }

    /**
     * @param array<int,mixed> $options
     */
    private function performCurlRequest(string $uri, array $options): int
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('cURL extension is not available (ext-curl is required)');
        }

        $handle = curl_init($uri);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize cURL handle');
        }

        if (!curl_setopt_array($handle, $options)) {
            throw new \RuntimeException('Unable to configure cURL request');
        }

        if (curl_exec($handle) !== true) {
            $message = curl_error($handle);
            if ($message === '') {
                $message = 'unknown cURL transport error';
            }
            throw new \RuntimeException($message);
        }

        return curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Database;

final class NativeHttpTransport implements HttpTransportInterface
{
    /**
     * @var \Closure(string,array<int,mixed>):array{statusCode:int,body:string}
     */
    private \Closure $curlPerformer;

    public function __construct(?callable $curlPerformer = null)
    {
        $this->curlPerformer = $curlPerformer !== null
            ? \Closure::fromCallable($curlPerformer)
            : \Closure::fromCallable([$this, 'performCurlRequest']);
    }

    #[\Override]
    public function postJson(
        string $uri,
        array $headers,
        string $jsonBody,
        float $timeoutSeconds
    ): HttpTransportResponse {
        return $this->request(
            uri: $uri,
            headers: $headers,
            body: $jsonBody,
            timeoutSeconds: $timeoutSeconds
        );
    }

    #[\Override]
    public function postForm(
        string $uri,
        array $headers,
        array $formParams,
        float $timeoutSeconds
    ): HttpTransportResponse {
        return $this->request(
            uri: $uri,
            headers: $headers,
            body: http_build_query($formParams, '', '&', PHP_QUERY_RFC3986),
            timeoutSeconds: $timeoutSeconds
        );
    }

    /**
     * @param array<string,string> $headers
     */
    private function request(
        string $uri,
        array $headers,
        string $body,
        float $timeoutSeconds
    ): HttpTransportResponse {
        $this->assertHttpUriScheme($uri);
        $options = $this->buildCurlOptions($headers, $body, $timeoutSeconds);

        try {
            $result = ($this->curlPerformer)($uri, $options);
        } catch (\Throwable $error) {
            $safeUri = ExceptionMessageSanitizer::redactUriForExceptionMessage($uri);
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($error->getMessage(), 512);
            $safeMessage = str_replace($uri, $safeUri, $safeMessage);
            throw new \RuntimeException("HTTP request failed ({$safeUri}): {$safeMessage}");
        }

        return new HttpTransportResponse(
            statusCode: (int)$result['statusCode'],
            body: (string)$result['body']
        );
    }

    /**
     * @param array<string,string> $headers
     * @return array<int,mixed>
     */
    private function buildCurlOptions(array $headers, string $body, float $timeoutSeconds): array
    {
        $timeoutMs = max(1, (int)ceil($timeoutSeconds * 1000));
        $headerLines = $this->formatHeaders($headers);
        $curlHeaders = $headerLines === '' ? [] : explode("\r\n", $headerLines);

        $options = [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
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

    /**
     * @param array<int,mixed> $options
     * @return array{statusCode:int,body:string}
     */
    private function performCurlRequest(string $uri, array $options): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('cURL extension is not available (ext-curl is required)');
        }

        $handle = curl_init($uri);
        if ($handle === false) {
            throw new \RuntimeException('Unable to initialize cURL handle');
        }

        try {
            if (!curl_setopt_array($handle, $options)) {
                throw new \RuntimeException('Unable to configure cURL request');
            }

            $result = curl_exec($handle);
            if (!is_string($result)) {
                $message = curl_error($handle);
                if ($message === '') {
                    $message = 'unknown cURL transport error';
                }
                throw new \RuntimeException($message);
            }

            return [
                'statusCode' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                'body' => $result,
            ];
        } finally {
            curl_close($handle);
        }
    }

    private function assertHttpUriScheme(string $uri): void
    {
        $parts = parse_url($uri);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        if ($scheme === 'http' || $scheme === 'https') {
            return;
        }

        $safeUri = ExceptionMessageSanitizer::redactUriForExceptionMessage($uri);
        throw new \RuntimeException(
            "HTTP request failed ({$safeUri}): native transport supports only absolute http(s) URIs"
        );
    }

    /**
     * @param array<string,string> $headers
     */
    private function formatHeaders(array $headers): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $normalizedName = $this->normalizeHeaderName($name);
            $normalizedValue = $this->normalizeHeaderValue($value, $normalizedName);
            $lines[] = $normalizedName . ': ' . $normalizedValue;
        }

        return implode("\r\n", $lines);
    }

    private function normalizeHeaderName(mixed $name): string
    {
        if (!is_string($name)) {
            throw new \RuntimeException('HTTP header name must be string.');
        }
        if ($name !== trim($name)) {
            throw new \RuntimeException('HTTP header name must not contain leading/trailing whitespace.');
        }
        $normalized = $name;
        if ($normalized === '') {
            throw new \RuntimeException('HTTP header name must not be empty.');
        }
        if (preg_match('/^[!#$%&*+.^_`|~0-9A-Za-z-]+$/', $normalized) !== 1) {
            throw new \RuntimeException("HTTP header name '{$normalized}' contains invalid characters.");
        }

        return $normalized;
    }

    private function normalizeHeaderValue(mixed $value, string $name): string
    {
        if (!is_scalar($value) && $value !== null) {
            throw new \RuntimeException("HTTP header '{$name}' value must be scalar.");
        }
        $normalized = (string)$value;
        if (preg_match('/[\r\n\x00]/', $normalized) === 1) {
            throw new \RuntimeException("HTTP header '{$name}' value contains forbidden characters.");
        }

        return $normalized;
    }

}

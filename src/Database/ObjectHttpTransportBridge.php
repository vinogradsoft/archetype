<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * Bridges legacy Guzzle-like clients to HttpTransportInterface without hard dependency.
 * The object must expose `post(string $uri, array $options): object` and
 * response object must expose `getStatusCode(): int` and `getBody(): mixed`.
 */
final class ObjectHttpTransportBridge implements HttpTransportInterface
{
    public function __construct(
        private readonly object $client
    ) {
        if (!method_exists($this->client, 'post')) {
            $class = $this->client::class;
            throw new \RuntimeException("HTTP bridge client '{$class}' must have post() method");
        }
    }

    #[\Override]
    public function postJson(
        string $uri,
        array $headers,
        string $jsonBody,
        float $timeoutSeconds
    ): HttpTransportResponse {
        $normalizedHeaders = $this->normalizeHeaders($headers);

        return $this->post(
            uri: $uri,
            options: [
                'headers' => $normalizedHeaders,
                'body' => $jsonBody,
                'timeout' => $timeoutSeconds,
                'http_errors' => false,
                'allow_redirects' => false,
            ]
        );
    }

    #[\Override]
    public function postForm(
        string $uri,
        array $headers,
        array $formParams,
        float $timeoutSeconds
    ): HttpTransportResponse {
        $normalizedHeaders = $this->normalizeHeaders($headers);

        return $this->post(
            uri: $uri,
            options: [
                'headers' => $normalizedHeaders,
                'form_params' => $formParams,
                'timeout' => $timeoutSeconds,
                'http_errors' => false,
                'allow_redirects' => false,
            ]
        );
    }

    /**
     * @param array<string,mixed> $options
     */
    private function post(string $uri, array $options): HttpTransportResponse
    {
        $this->assertHttpUriScheme($uri);

        try {
            /** @var object $response */
            $response = $this->client->post($uri, $options);
        } catch (\Throwable $e) {
            $safeUri = $this->redactUriForExceptionMessage($uri);
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($e->getMessage(), 512);
            $safeMessage = str_replace($uri, $safeUri, $safeMessage);
            throw new \RuntimeException("HTTP request failed ({$safeUri}): {$safeMessage}", (int)$e->getCode(), $e);
        }

        if (!method_exists($response, 'getStatusCode') || !method_exists($response, 'getBody')) {
            $class = $response::class;
            throw new \RuntimeException("HTTP bridge response '{$class}' must provide getStatusCode() and getBody()");
        }

        $status = (int)$response->getStatusCode();
        $body = (string)$response->getBody();
        return new HttpTransportResponse($status, $body);
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalizedName = $this->normalizeHeaderName($name);
            $normalizedValue = $this->normalizeHeaderValue($value, $normalizedName);
            $normalized[$normalizedName] = $normalizedValue;
        }

        return $normalized;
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

    private function assertHttpUriScheme(string $uri): void
    {
        $parts = parse_url($uri);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        if ($scheme === 'http' || $scheme === 'https') {
            return;
        }

        $safeUri = $this->redactUriForExceptionMessage($uri);
        throw new \RuntimeException(
            "HTTP request failed ({$safeUri}): bridge transport supports only absolute http(s) URIs"
        );
    }

    private function redactUriForExceptionMessage(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '<empty>';
        }
        $parts = parse_url($uri);
        if (is_array($parts)) {
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            $host = strtolower((string)($parts['host'] ?? ''));
            $port = $parts['port'] ?? null;
            $path = (string)($parts['path'] ?? '');

            $safe = '';
            if ($scheme !== '') {
                $safe .= $scheme . '://';
            }
            if ($host !== '') {
                $safe .= $host;
            }
            if (is_int($port) && $port > 0) {
                $safe .= ':' . $port;
            }
            if ($path !== '') {
                $safe .= $path;
            }
            if ($safe !== '') {
                return $this->sanitizeOneLine($safe);
            }
        }

        $base = (string)(preg_split('/[?#]/', $uri, 2)[0] ?? $uri);
        $base = preg_replace('#//[^/]*@#', '//<redacted>@', $base) ?? $base;
        return $this->sanitizeOneLine($base);
    }

    private function sanitizeOneLine(string $value, int $maxLen = 256): string
    {
        $value = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $value);
        $value = preg_replace('/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', '', $value) ?? $value;
        if (strlen($value) > $maxLen) {
            return substr($value, 0, $maxLen) . '...';
        }
        return $value;
    }
}

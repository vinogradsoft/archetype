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
            $class = ExceptionMessageSanitizer::sanitizeOneLine($this->client::class);
            throw new InvalidHttpInput("HTTP bridge client '{$class}' must have post() method", 'http_client must have post() method');
        }
    }

    #[\Override]
    public function supportsIpPinning(): bool
    {
        return false;
    }

    #[\Override]
    public function postJson(
        string $uri,
        array $headers,
        string $jsonBody,
        float $timeoutSeconds,
        ?array $pinnedIps = null,
    ): HttpTransportResponse {
        $normalizedHeaders = HttpHeaders::normalize($headers);

        return $this->post(
            uri: $uri,
            pinnedIps: $pinnedIps,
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
        float $timeoutSeconds,
        ?array $pinnedIps = null,
    ): HttpTransportResponse {
        $normalizedHeaders = HttpHeaders::normalize($headers);

        return $this->post(
            uri: $uri,
            pinnedIps: $pinnedIps,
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
     * @param list<string>|null $pinnedIps
     */
    private function post(string $uri, array $options, ?array $pinnedIps): HttpTransportResponse
    {
        if ($pinnedIps !== null) {
            throw new InvalidHttpInput('HTTP bridge does not support IP pinning', 'transport does not support IP pinning');
        }
        HttpSecurityValidator::transportEndpoint($uri, 'bridge');

        try {
            $response = $this->client->post($uri, $options);
            if (!is_object($response) || !method_exists($response, 'getStatusCode') || !method_exists($response, 'getBody')) {
                $class = get_debug_type($response);
                throw new \RuntimeException("HTTP bridge response '{$class}' must provide getStatusCode() and getBody()");
            }

            return new HttpTransportResponse((int)$response->getStatusCode(), (string)$response->getBody());
        } catch (\Throwable $e) {
            $message = ExceptionMessageSanitizer::transportError($e->getMessage(), $uri);
            throw new \RuntimeException($message, (int)$e->getCode(), $e);
        }
    }
}

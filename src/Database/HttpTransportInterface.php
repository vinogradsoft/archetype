<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * Minimal HTTP transport contract used by HttpClient and OAuth2 token flows.
 *
 * Security/behavior contract for implementations:
 * - MUST NOT follow redirects (or must revalidate redirect targets against the same endpoint policy).
 * - MUST return response body even for non-2xx responses (caller decides retry/error policy).
 * - MUST respect timeoutSeconds.
 * - MUST accept only absolute http(s) URIs; non-http(s) schemes should fail-fast.
 * - For https endpoints, TLS peer/host verification MUST stay enabled.
 *
 * Note: HttpClient validates header name/value (CR/LF/NUL) before delegating to transport as defense-in-depth,
 * but transports should still avoid unsafe header serialization.
 */
interface HttpTransportInterface
{
    /**
     * @param array<string,string> $headers
     */
    public function postJson(
        string $uri,
        array $headers,
        string $jsonBody,
        float $timeoutSeconds
    ): HttpTransportResponse;

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed> $formParams
     */
    public function postForm(
        string $uri,
        array $headers,
        array $formParams,
        float $timeoutSeconds
    ): HttpTransportResponse;
}

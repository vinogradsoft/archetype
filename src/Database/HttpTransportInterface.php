<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * Minimal HTTP transport contract used by HttpClient and OAuth2 token flows.
 *
 * Security/behavior contract for implementations:
 * - MUST NOT follow redirects.
 * - With pinned IPs, connect only to an address in this request's non-empty list or fail
 *   before sending. Keep the original host for HTTP and TLS. No independent DNS lookup,
 *   proxy resolution or connection reuse outside this list. Only null delegates resolution.
 * - MUST enforce maxResponseBytes while receiving the body, after any decompression, including
 *   non-2xx responses. Stop before appending an overflowing chunk and throw HttpResponseTooLarge.
 * - MUST return the body for every status within the limit (caller decides retry/error policy).
 * - MUST respect timeoutSeconds.
 * - MUST accept only absolute http(s) URIs; non-http(s) schemes should fail-fast.
 * - For https endpoints, TLS peer/host verification MUST stay enabled.
 *
 * Note: HttpClient validates header name/value (CR/LF/NUL) before delegating to transport as defense-in-depth,
 * but transports should still avoid unsafe header serialization.
 */
interface HttpTransportInterface
{
    /** Report support for both request types without performing I/O. */
    public function supportsIpPinning(): bool;

    /**
     * @param array<string,string> $headers
     * @param list<string>|null $pinnedIps
     */
    public function postJson(
        string $uri,
        array $headers,
        string $jsonBody,
        float $timeoutSeconds,
        ?array $pinnedIps = null,
        int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES,
    ): HttpTransportResponse;

    /**
     * @param array<string,string> $headers
     * @param list<string>|null $pinnedIps
     * @param array<string,mixed> $formParams
     */
    public function postForm(
        string $uri,
        array $headers,
        array $formParams,
        float $timeoutSeconds,
        ?array $pinnedIps = null,
        int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES,
    ): HttpTransportResponse;
}

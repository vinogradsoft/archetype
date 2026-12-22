<?php
declare(strict_types=1);

namespace Archetype\Database;

final class NativeHttpTransport implements HttpTransportInterface
{
    /**
     * @var \Closure(string,array<int,mixed>):array{statusCode:int,body:string}
     */
    private \Closure $curlPerformer;

    /**
     * @var null|\Closure(string,int):list<string>
     */
    private ?\Closure $resolveProvider;

    /**
     * @param null|callable(string,array<int,mixed>):array{statusCode:int,body:string} $curlPerformer
     * @param null|callable(string,int):list<string> $resolveProvider Returns validated IPs for CURLOPT_RESOLVE pinning.
     */
    public function __construct(?callable $curlPerformer = null, ?callable $resolveProvider = null)
    {
        $this->curlPerformer = $curlPerformer !== null
            ? \Closure::fromCallable($curlPerformer)
            : \Closure::fromCallable([$this, 'performCurlRequest']);
        $this->resolveProvider = $resolveProvider !== null
            ? \Closure::fromCallable($resolveProvider)
            : null;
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
        $endpoint = HttpSecurityValidator::transportEndpoint($uri, 'native');
        $resolveEntries = $this->buildResolveEntries($endpoint);
        $options = $this->buildCurlOptions($headers, $body, $timeoutSeconds, $resolveEntries);

        try {
            $result = ($this->curlPerformer)($uri, $options);
        } catch (\Throwable $error) {
            throw new \RuntimeException(ExceptionMessageSanitizer::transportError($error->getMessage(), $uri));
        }

        return new HttpTransportResponse(
            statusCode: $result['statusCode'],
            body: $result['body']
        );
    }

    /**
     * @param array<string,string> $headers
     * @param list<string> $resolveEntries CURLOPT_RESOLVE entries (e.g. ["host:port:ip1,ip2"])
     * @return array<int,mixed>
     */
    private function buildCurlOptions(array $headers, string $body, float $timeoutSeconds, array $resolveEntries = []): array
    {
        $timeoutMs = max(1, (int)ceil($timeoutSeconds * 1000));
        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . HttpHeaders::value($name, $value);
        }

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

        if ($resolveEntries !== []) {
            $options[CURLOPT_RESOLVE] = $resolveEntries;
        }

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
     * Builds CURLOPT_RESOLVE entries from the resolve provider for DNS pinning.
     *
     * @param array{scheme:string,host:string,port?:int,...} $parts
     * @return list<string> Entries like ["host:port:ip1,ip2"], or empty if pinning is not applicable.
     */
    private function buildResolveEntries(array $parts): array
    {
        if ($this->resolveProvider === null) {
            return [];
        }

        $host = strtolower($parts['host']);
        // IP literal — no DNS to rebind, skip pinning.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);

        $ips = ($this->resolveProvider)($host, $port);
        if ($ips === []) {
            return [];
        }

        return [$host . ':' . $port . ':' . implode(',', $ips)];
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
            'statusCode' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'body' => $result,
        ];
    }
}

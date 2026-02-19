<?php
declare(strict_types=1);

namespace Archetype\Database;

final class OAuth2ClientCredentialsTokenProvider implements TokenProvider
{
    private ?string $accessToken = null;
    private int $expiresAt = 0; // unix time
    private const LEEWAY = 60;  
    /** @var null|callable(string):void */
    private $endpointValidator = null;
    private bool $includeErrorBodyInException = false;

    /**
     * @param array<string,string> $extraForm
     */
    public function __construct(
        private readonly string $name,
        private readonly HttpTransportInterface $http,
        private readonly string $tokenUrl,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly array $extraForm = [],
        ?callable $endpointValidator = null,
        bool $includeErrorBodyInException = false,
    )
    {
        $this->endpointValidator = $endpointValidator;
        $this->includeErrorBodyInException = $includeErrorBodyInException;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function getToken(): string
    {
        if ($this->accessToken === null || (time() + self::LEEWAY) >= $this->expiresAt) {
            $this->refresh();
        }
        return $this->accessToken;
    }

    #[\Override]
    public function refresh(): void
    {
        $this->assertEndpointAllowed($this->tokenUrl);

        try {
            $resp = $this->http->postForm(
                $this->tokenUrl,
                ['Accept' => 'application/json'],
                [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ] + $this->extraForm,
                5.0
            );
        } catch (\Throwable $e) {
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($e->getMessage(), 512);
            $safeTokenUrl = ExceptionMessageSanitizer::redactUriForExceptionMessage($this->tokenUrl);
            $safeMessage = str_replace($this->tokenUrl, $safeTokenUrl, $safeMessage);
            throw new \RuntimeException("OAuth2 token request failed: {$safeMessage}", (int)$e->getCode(), $e);
        }

        if ($resp->statusCode >= 400) {
            $message = "OAuth2 token request failed with HTTP {$resp->statusCode}";

            $error = $this->tryExtractOAuthErrorCode($resp->body);
            if ($error !== null) {
                $message .= " (error={$error})";
            }

            if ($this->includeErrorBodyInException) {
                $message .= ': ' . $this->sanitizeBodyForExceptionMessage($resp->body);
            }

            throw new \RuntimeException($message);
        }

        $data = json_decode($resp->body, true, flags: JSON_THROW_ON_ERROR);

        $token = (string)($data['access_token'] ?? '');
        $ttl = (int)($data['expires_in'] ?? 0);

        if ($token === '' || $ttl <= 0) {
            throw new \RuntimeException('OAuth2 token response is missing access_token/expires_in');
        }
        if (preg_match('/[\\r\\n\\x00]/', $token) === 1) {
            throw new \RuntimeException('OAuth2 access_token contains forbidden characters');
        }

        $this->accessToken = $token;
        $this->expiresAt = time() + $ttl;
    }

    private function assertEndpointAllowed(string $uri): void
    {
        if ($this->endpointValidator === null) {
            return;
        }
        ($this->endpointValidator)($uri);
    }

    private function tryExtractOAuthErrorCode(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        // Avoid attempting to decode huge/binary bodies.
        if (strlen($body) > 10_240) {
            return null;
        }

        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $error = $data['error'] ?? null;
        if (!is_string($error)) {
            return null;
        }
        $error = trim($error);
        if ($error === '') {
            return null;
        }

        $error = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($error, 128);
        return $error !== '' ? $error : null;
    }

    private function sanitizeBodyForExceptionMessage(string $body): string
    {
        return ExceptionMessageSanitizer::sanitizeAndRedactSecrets($body, 4096);
    }
}

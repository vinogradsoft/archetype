<?php
declare(strict_types=1);

namespace Archetype\Database;

final class HttpTransportResponse
{
    public const int DEFAULT_MAX_BYTES = 4 * 1024 * 1024;
    private const int MAX_BYTES = 64 * 1024 * 1024;

    public function __construct(
        public readonly int $statusCode,
        public readonly string $body,
    ) {
    }

    /** @internal Shared by config, production policy, direct clients and native transport calls. */
    public static function requireLimit(mixed $limit, string $clientName = 'default'): int
    {
        if (!is_int($limit) || $limit < 1 || $limit > self::MAX_BYTES) {
            throw InvalidHttpInput::option($clientName, 'max_response_bytes must be an integer from 1 to ' . self::MAX_BYTES);
        }
        return $limit;
    }

    /** A final check before status handling or JSON decoding, even with a custom transport. */
    public function assertWithinLimit(int $limit): void
    {
        if (strlen($this->body) > $limit) {
            throw new HttpResponseTooLarge($limit);
        }
    }
}

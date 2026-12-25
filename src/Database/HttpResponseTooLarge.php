<?php
declare(strict_types=1);

namespace Archetype\Database;

/** The response body exceeded the configured byte limit. Retrying cannot correct the limit. */
final class HttpResponseTooLarge extends \RuntimeException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct("HTTP response exceeds max_response_bytes ({$limit} bytes).");
    }

    /** @internal Transport decorators may wrap the refusal with request details. Drop that chain. */
    public static function rethrowIfPresent(\Throwable $error): void
    {
        do {
            if ($error instanceof self) {
                throw new self($error->limit);
            }
            $error = $error->getPrevious();
        } while ($error !== null);
    }
}

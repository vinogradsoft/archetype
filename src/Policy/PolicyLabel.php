<?php
declare(strict_types=1);

namespace Archetype\Policy;

/** @internal Labels interpolated into production policy diagnostics. */
final class PolicyLabel
{
    public static function validate(string $label, string $subject): void
    {
        $reason = match (true) {
            $label === '' => 'must be non-empty printable label',
            $label !== trim($label) => 'leading/trailing whitespace is not allowed',
            preg_match('/[\x00-\x1F\x7F]/', $label) === 1 => 'control characters are not allowed',
            strlen($label) > 128 => 'length must be <= 128',
            default => null,
        };
        if ($reason !== null) {
            throw new \RuntimeException("Invalid {$subject}: {$reason}");
        }
    }
}

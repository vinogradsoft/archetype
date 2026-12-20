<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class DuplicateDeclarationException extends \RuntimeException
{
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly string $value,
        public readonly ?string $profile = null,
    ) {
        $context = $kind === 'statement' ? ' (profile ' . ($profile ?? 'fallback') . ')' : '';
        parent::__construct("Duplicate {$kind} {$key}: {$value}{$context}");
    }
}

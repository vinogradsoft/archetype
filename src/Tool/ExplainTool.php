<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Diagnostics\StatementExplanation;

final readonly class ExplainTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    /** @return array<string,mixed> */
    public function execute(MappingOptions $options, string $statement, ?string $namespace = null): array
    {
        if (trim($statement) === '') {
            throw new ToolException('Missing required option --statement', ToolException::EXIT_INVALID_INPUT);
        }
        $warnings = [];
        // Compiler advisories must not precede the JSON document when display_errors is enabled.
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if ((error_reporting() & $severity) !== 0) {
                $warnings[] = $message;
            }
            return true;
        }, E_USER_WARNING);
        try {
            $loaded = (new MappingLoader($this->repoRoot))->load($options);
        } finally {
            restore_error_handler();
        }
        $matches = [];
        foreach ($loaded->mappings as $mapping) {
            $name = $mapping->mapper->getNamespace();
            if ($namespace !== null && $name !== ltrim($namespace, '\\')) {
                continue;
            }
            $selected = $mapping->mapper->getStatement($statement);
            if ($selected !== null) {
                $matches[$name] = [$mapping, $selected];
            }
        }
        if ($matches === []) {
            $label = $namespace === null ? $statement : "{$namespace}::{$statement}";
            throw new ToolException("Unknown statement '{$label}' in the selected profile", ToolException::EXIT_INVALID_INPUT);
        }
        if (count($matches) > 1) {
            $names = implode(', ', array_keys($matches));
            throw new ToolException("Ambiguous statement '{$statement}', choose --namespace from {$names}", ToolException::EXIT_INVALID_INPUT);
        }

        [$mapping, $selected] = reset($matches);
        return [
            'source' => $loaded->sourceOf($mapping, $selected),
            'requestedProfile' => $options->profile,
            'fetchProfile' => $options->fetchProfile,
            'warnings' => $warnings,
            ...StatementExplanation::describe($mapping, $selected),
        ];
    }
}

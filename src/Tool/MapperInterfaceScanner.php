<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Util\LocalPath;

/** @internal Find attributed declarations without executing the input or resolving attribute aliases. */
final class MapperInterfaceScanner
{
    /** @return list<string> Fully qualified names in declaration order. */
    public static function candidates(string $file, bool $requireCompleteInputs): array
    {
        $source = LocalPath::read($file);
        if ($source === false) {
            throw new ToolException("Cannot read PHP mapping input: {$file}", ToolException::EXIT_IO);
        }
        if (!$requireCompleteInputs && stripos($source, 'interface') === false) {
            return [];
        }

        // A broken PHP file must never look like an intentionally removed mapper.
        try {
            $tokens = \PhpToken::tokenize($source, $requireCompleteInputs ? TOKEN_PARSE : 0);
        } catch (\CompileError $error) {
            throw new ToolException("Invalid PHP in {$file}:{$error->getLine()}: " . $error->getMessage(), ToolException::EXIT_INVALID_INPUT);
        }

        $names = [];
        $prefix = '';
        $previous = null;
        $expectName = false;
        foreach ($tokens as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($previous?->id === T_NAMESPACE) {
                if ($token->is([T_STRING, T_NAME_QUALIFIED])) {
                    $prefix = $token->text . '\\';
                } elseif ($token->text === '{') {
                    $prefix = '';
                }
            } elseif ($expectName && $token->id === T_STRING) {
                $names[] = $prefix . $token->text;
            }
            // The last attribute group ends immediately before the interface keyword.
            $expectName = $token->id === T_INTERFACE && $previous?->text === ']';
            $previous = $token;
        }
        return $names;
    }
}

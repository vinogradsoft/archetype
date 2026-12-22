<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlScan;

/** @internal Literal SQL interleaved with local binding keys and active text substitutions. */
final readonly class SqlTextFragment
{
    /** @var list<string|ParameterBinding|array{text:string}> */
    public array $parts;
    public bool $guardJoins;

    /**
     * @param list<string|ParameterBinding> $spans Each binding follows a literal ending in a colon.
     * @param string[] $params Unconditional names within this fragment, in binding order.
     */
    public function __construct(
        array $spans,
        SqlDialect $dialect,
        public ?SqlTextNode $node = null,
        public array $params = [],
        public bool $wholeItem = false,
    ) {
        if ($node !== null && $node->getTextParams() === []) {
            $this->parts = $spans;
            $this->guardJoins = false;
            return;
        }
        $parts = [];
        $guard = false;
        foreach ($spans as $span) {
            if (!is_string($span)) {
                $parts[] = $span;
                continue;
            }
            $start = 0;
            foreach (SqlLexer::scan($span, SqlScan::TextParameters, $dialect->lexerMode()) as $at => $name) {
                if ($start < $at) {
                    $parts[] = substr($span, $start, $at - $start);
                }
                $start = $at + strlen($name) + 3;
                // A substitution may be empty, contain a binding or join a local key.
                if (($at === 0 ? $parts !== [] : !str_contains(SqlLexicalRules::BEFORE_PARAMETER, $span[$at - 1]))
                    || (isset($span[$start]) && !str_contains(SqlLexicalRules::AFTER_PARAMETER, $span[$start]))) {
                    $guard = true;
                }
                $parts[] = ['text' => $name];
            }
            if ($start < strlen($span)) {
                $parts[] = substr($span, $start);
            }
        }
        $this->parts = $parts;
        $this->guardJoins = $guard;
    }

    /** The separator may touch two values. The opening and closing touch only one. */
    public static function guardLoop(SqlForeachNode $node): bool
    {
        $separator = $node->getSeparator() ?? '';
        $open = $node->getOpen() ?? '';
        $close = $node->getClose() ?? '';
        return $separator === ''
            || !str_contains(SqlLexicalRules::AFTER_PARAMETER, $separator[0])
            || !str_contains(SqlLexicalRules::BEFORE_PARAMETER, $separator[-1])
            || ($open !== '' && !str_contains(SqlLexicalRules::BEFORE_PARAMETER, $open[-1]))
            || ($close !== '' && !str_contains(SqlLexicalRules::AFTER_PARAMETER, $close[0]));
    }
}

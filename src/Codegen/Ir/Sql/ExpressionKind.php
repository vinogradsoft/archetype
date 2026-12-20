<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

/** @internal Operations recognized by the two XML expression grammars. */
enum ExpressionKind: string
{
    case Literal = 'literal';
    case Path = 'path';
    case Group = 'group';
    case Not = '!';
    case And = 'and';
    case Or = 'or';
    case Equal = '==';
    case NotEqual = '!=';
    case IsNull = '== null';
    case IsNotNull = '!= null';
    case Less = '<';
    case LessEqual = '<=';
    case Greater = '>';
    case GreaterEqual = '>=';
    case Concat = '.';
    case Trim = 'trim';
    case Upper = 'upper';
}

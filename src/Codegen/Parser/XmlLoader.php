<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\MappingException;

/** @internal Only parse supplied bytes. Mapper input never needs a DTD or an external resource. */
final class XmlLoader
{
    public static function parse(string $xml, bool $preserveCdata = false, bool $bigLines = false): \DOMDocument
    {
        if ($xml === '') {
            throw new MappingException('Invalid XML: empty document');
        }
        $doc = new \DOMDocument();
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse = false;

        $previous = libxml_use_internal_errors(true);
        try {
            libxml_clear_errors();
            if (!$doc->loadXML($xml, self::flags($preserveCdata, $bigLines))) {
                $message = trim(libxml_get_errors()[0]->message ?? 'Unknown XML parse error');
                throw new MappingException("Invalid XML: {$message}");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($doc->doctype !== null) {
            throw new MappingException('DOCTYPE is not allowed in mapper XML');
        }
        return $doc;
    }

    public static function flags(bool $preserveCdata, bool $bigLines): int
    {
        // PHP 8.4 can also be built against libxml older than 2.13.
        $flags = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0);
        if (!$preserveCdata) {
            $flags |= LIBXML_NOCDATA;
        }
        if ($bigLines) {
            $flags |= LIBXML_BIGLINES;
        }
        return $flags;
    }
}

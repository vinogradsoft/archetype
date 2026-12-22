<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

use Archetype\Codegen\MappingException;

/** @internal Identify the failed input without parsing libxml messages or reopening the file. */
final class XmlInputException extends \RuntimeException
{
    public readonly bool $looksLikePhp;

    public function __construct(public readonly string $path, string $xml, MappingException $error)
    {
        $this->looksLikePhp = preg_match('/\A(?:\xEF\xBB\xBF)?\s*<\?php(?:\s|$)/i', $xml) === 1;
        parent::__construct("{$path}: " . $error->getMessage(), 0, $error);
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class TemplateRenderer
{
    public function __construct(
        private readonly string $baseDir
    ) {}

    /**
     * @param array<string, string> $vars
     */
    public function render(string $template, array $vars): string
    {
        $path = rtrim($this->baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $template;
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException("Failed to load template: {$path}");
        }

        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{' . $key . '}}'] = $value;
        }

        return strtr($contents, $replacements);
    }
}

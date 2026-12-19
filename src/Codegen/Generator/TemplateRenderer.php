<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class TemplateRenderer
{
    private const string BUNDLED = __DIR__ . '/templates';

    /** @var array<string, string> Bundled sources shared by the mappers in this generation. */
    private array $sources = [];

    public function __construct(
        private readonly string $baseDir = self::BUNDLED
    ) {}

    /**
     * New fragments are optional in existing custom template directories.
     * @param array<string, string> $vars
     */
    public function renderFragment(string $template, array $vars): string
    {
        $renderer = $this->baseDir === self::BUNDLED || is_file($this->baseDir . DIRECTORY_SEPARATOR . $template)
            ? $this : new self();
        return rtrim($renderer->render($template, $vars), "\r\n");
    }

    /**
     * @param array<string, string> $vars
     */
    public function render(string $template, array $vars): string
    {
        $path = rtrim($this->baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $template;
        $contents = $this->sources[$template] ?? null;
        if ($contents === null) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new \RuntimeException("Failed to load template: {$path}");
            }
            if ($this->baseDir === self::BUNDLED) {
                $this->sources[$template] = $contents;
            }
        }

        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{' . $key . '}}'] = $value;
        }

        return strtr($contents, $replacements);
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

/** File layout shared by all generators. The caller supplies the already indented class members. */
class PhpClassWriter
{
    /**
     * @param list<string> $interfaces
     * @param list<string> $imports
     */
    public function render(
        string $namespace,
        string $name,
        string $body,
        ?string $parent = null,
        array $interfaces = [],
        array $imports = [],
    ): string {
        $writer = new CodeWriter();
        $writer->raw($this->header($namespace, $name));
        $writer->blank();
        if ($namespace !== '') {
            $writer->line("namespace {$namespace};");
            $writer->blank();
        }
        foreach ($imports as $import) {
            $writer->line("use {$import};");
        }
        if ($imports !== []) {
            $writer->blank();
        }
        $declaration = "final class {$name}";
        if ($parent !== null) {
            $declaration .= " extends {$parent}";
        }
        if ($interfaces !== []) {
            $declaration .= ' implements ' . implode(', ', $interfaces);
        }
        $writer->line($declaration);
        $writer->line('{');
        return $writer->toString() . "\n" . $body . "\n}\n";
    }

    /** Return the prologue before the namespace, without a trailing newline. */
    protected function header(string $namespace, string $name): string
    {
        return "<?php\ndeclare(strict_types=1);";
    }
}

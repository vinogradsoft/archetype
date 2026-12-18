<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\XmlMerge\XmlMergeException;

final class XmlMergeTool
{
    private readonly string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(XmlMergeOptions $options): XmlMergeResult
    {
        if ($options->inPath === '') {
            throw new ToolException('Missing required input path', ToolException::EXIT_INVALID_INPUT);
        }

        $merged = (new MappingInput($options->inPath))->merge(failOnConflict: false);
        $blocked = $options->strict && $merged->hasConflicts();
        $output = new XmlMergeOutput(
            $blocked ? null : $this->absolutePath($options->outDir),
            $this->absolutePath($options->reportOut),
            $merged->mergedXml,
        );

        $origins = array_map(
            static fn($origin): array => [
                'mapperKey' => $origin->mapperKey,
                'kind' => $origin->kind,
                'id' => $origin->id,
                ...($origin->profile === null ? [] : ['profile' => $origin->profile]),
                'sourceFile' => $origin->sourceFile,
            ],
            array_values($merged->origins)
        );
        $conflicts = array_map(static fn($item): array => $item->toArray(), $merged->conflicts);

        $result = new XmlMergeResult(
            inputPath: $options->inPath,
            files: array_keys($merged->mapperKeyByFile),
            mapperKeys: array_map('strval', array_keys($merged->mergedXml)),
            writtenFiles: $output->paths(),
            conflicts: $conflicts,
            origins: $origins,
            outDir: $options->outDir,
            reportOut: $options->reportOut,
        );

        $output->write($result, $options->pretty);
        if ($blocked) {
            throw new ToolException((new XmlMergeException($merged->conflicts))->getMessage(), ToolException::EXIT_INVALID_INPUT);
        }

        return $result;
    }

    private function absolutePath(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }
        if (preg_match('/^[A-Za-z]:\\\\/', $path) === 1) {
            return $path;
        }
        return $this->repoRoot . DIRECTORY_SEPARATOR . $path;
    }
}

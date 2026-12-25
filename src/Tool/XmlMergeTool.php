<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Output\OutputException;
use Archetype\Util\LocalPath;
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
        $merged = (new MappingInput($options->inputPaths))->merge(failOnConflict: false);
        $blocked = $options->strict && $merged->hasConflicts();
        $origins = [];
        foreach ($merged->origins() as $origin) {
            $origins[] = [
                'mapperKey' => $origin->mapperKey,
                'kind' => $origin->kind,
                'id' => $origin->id,
                ...($origin->profile === null ? [] : ['profile' => $origin->profile]),
                'sourceFile' => $origin->sourceFile,
            ];
        }
        $conflicts = array_map(static fn($item): array => $item->toArray(), $merged->conflicts);

        try {
            $output = new XmlMergeOutput(
                $blocked ? null : $this->absolutePath($options->outDir),
                $this->absolutePath($options->reportOut),
                $merged->mergedXml,
            );

            $result = new XmlMergeResult(
                inputPaths: $options->inputPaths,
                files: array_keys($merged->mapperKeyByFile),
                mapperKeys: array_map('strval', array_keys($merged->mergedXml)),
                writtenFiles: $output->paths(),
                conflicts: $conflicts,
                origins: $origins,
                outDir: $options->outDir,
                reportOut: $options->reportOut,
            );

            $output->write($result, $options->pretty);
        } catch (OutputException $error) {
            throw ToolException::output($error);
        }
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
        if (!LocalPath::isLocal($path)) {
            throw new ToolException('Expected a local XML output path', ToolException::EXIT_INVALID_INPUT);
        }
        if (!LocalPath::isRelative($path)) {
            return $path;
        }
        return $this->repoRoot . DIRECTORY_SEPARATOR . $path;
    }
}

<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\XmlMerge\XmlMergeException;

final class XmlMergeTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(XmlMergeOptions $options): XmlMergeResult
    {
        if ($options->inPath === '') {
            $this->fail('Missing required input path', ToolException::EXIT_INVALID_INPUT);
        }

        $merged = (new MappingInput($options->inPath))->merge(failOnConflict: false);
        $mapperKeys = array_map('strval', array_keys($merged->mergedXml));
        $writtenFiles = [];
        if ($options->outDir !== null && $options->outDir !== '') {
            $writtenFiles = $this->writeMergedXml($merged->mergedXml, $options->outDir);
        }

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
            mapperKeys: $mapperKeys,
            writtenFiles: $writtenFiles,
            conflicts: $conflicts,
            origins: $origins,
            outDir: $options->outDir,
            reportOut: $options->reportOut,
        );

        if ($options->reportOut !== null && $options->reportOut !== '') {
            $this->writeReport($result, $options->reportOut, $options->pretty);
        }

        if ($options->strict && $result->hasConflicts()) {
            throw new ToolException((new XmlMergeException($merged->conflicts))->getMessage(), ToolException::EXIT_INVALID_INPUT);
        }

        return $result;
    }

    /**
     * @param array<string,string> $mergedXml
     * @return list<string>
     */
    private function writeMergedXml(array $mergedXml, string $outDir): array
    {
        $dir = $this->absolutePath($outDir);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->fail("Failed to create output directory: {$dir}", ToolException::EXIT_IO);
        }

        $written = [];
        $i = 0;
        foreach ($mergedXml as $mapperKey => $xml) {
            $safe = preg_replace('/[^A-Za-z0-9_.-]+/', '_', (string)$mapperKey);
            if (!is_string($safe) || $safe === '') {
                $safe = 'mapper';
            }
            $path = $dir . DIRECTORY_SEPARATOR . sprintf('%04d-%s.xml', $i, $safe);
            if (file_put_contents($path, $xml) === false) {
                $this->fail("Failed to write merged XML file: {$path}", ToolException::EXIT_IO);
            }
            $written[] = $path;
            $i++;
        }

        return $written;
    }

    private function writeReport(XmlMergeResult $result, string $reportOut, bool $pretty): void
    {
        $path = $this->absolutePath($reportOut);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->fail("Failed to create report directory: {$dir}", ToolException::EXIT_IO);
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        $json = json_encode($result->toReportArray(), $flags);
        if (!is_string($json)) {
            $this->fail('Failed to encode merge report JSON', ToolException::EXIT_IO);
        }
        if (file_put_contents($path, $json) === false) {
            $this->fail("Failed to write merge report: {$path}", ToolException::EXIT_IO);
        }
    }

    private function absolutePath(string $path): string
    {
        if ($path === '') {
            return $path;
        }
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }
        if (preg_match('/^[A-Za-z]:\\\\/', $path) === 1) {
            return $path;
        }
        return $this->repoRoot . DIRECTORY_SEPARATOR . $path;
    }

    private function fail(string $message, int $code = ToolException::EXIT_GENERIC): never
    {
        throw new ToolException($message, $code);
    }
}

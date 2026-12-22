<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Schema\MappingSchemaExtractor;
use Archetype\Schema\SchemaExporter;
use Archetype\Schema\SchemaSnapshot;
use Archetype\Util\LocalPath;

/**
 * @internal Resolve the two inputs independently, including merge order for XML.
 * @phpstan-import-type Snapshot from SchemaSnapshot
 */
final class SchemaSnapshots
{
    /** @return Snapshot */
    public function database(?string $driver, ?string $schema): array
    {
        [$client] = (new DatabaseConnector())->connect($driver);
        try {
            return (new SchemaExporter())->export($client, $schema);
        } catch (\RuntimeException $failure) {
            throw ToolException::database($failure);
        }
    }

    /** @return array{Snapshot, Snapshot} */
    public function load(SchemaOptions $options, ?string $driver): array
    {
        // Discover both sets of files and check destinations before opening a database.
        $from = $this->snapshotSource('from', $options->from, $options->fromMapping);
        $to = $this->snapshotSource('to', $options->to, $options->toMapping);
        $destination = match ($options->action) {
            'apply' => $options->reportOut,
            'plan' => $options->verify ? null : $options->out,
            default => null,
        };
        if ($destination !== null && $destination !== '') {
            SchemaFiles::checkOutput($destination, [
                $from === 'db' ? null : $from,
                $to === 'db' ? null : $to,
                $options->manualApprovalPlan,
            ]);
        }
        return [
            $this->loadSnapshot($from, $driver, $options->schema),
            $this->loadSnapshot($to, $driver, $options->schema),
        ];
    }

    /** @param list<string> $mappings */
    private function snapshotSource(string $side, ?string $source, array $mappings): string|MappingInput
    {
        if ($source !== null && $source !== '') {
            if ($mappings !== []) {
                throw new ToolException("Cannot combine --{$side} with --{$side}-mapping");
            }
            return $source;
        }
        if ($mappings === []) {
            throw new ToolException('Missing --from/--from-mapping or --to/--to-mapping for diff/plan/apply');
        }
        return new MappingInput($mappings);
    }

    /** @return Snapshot */
    private function loadSnapshot(string|MappingInput $source, ?string $driver, ?string $schema): array
    {
        if ($source instanceof MappingInput) {
            return $this->loadMappingSnapshot($source);
        }
        if ($source === 'db') {
            return $this->database($driver, $schema);
        }
        if (!LocalPath::isLocal($source) || !is_file($source)) {
            throw new ToolException("Snapshot file not found: {$source}", ToolException::EXIT_INVALID_INPUT);
        }
        $json = SchemaFiles::readJson($source, 'snapshot');
        try {
            return SchemaSnapshot::fromJson($json);
        } catch (\InvalidArgumentException $error) {
            throw new ToolException("Invalid snapshot JSON: {$source}. " . $error->getMessage(), ToolException::EXIT_INVALID_INPUT, $error);
        }
    }

    /** @return Snapshot */
    private function loadMappingSnapshot(MappingInput $input): array
    {
        $merged = $input->merge();
        $parser = new MapperXmlParser();
        $compiler = new MappingCompiler();
        $schemas = [];
        foreach ($merged->mergedXml as $mapperKey => $xml) {
            try {
                $draft = $parser->parseDraft($xml);
                $compiler->validateDraft($draft);
            } catch (\RuntimeException $error) {
                throw new ToolException(MappingInput::parseError($merged, $mapperKey, $error), ToolException::EXIT_INVALID_INPUT, $error);
            }
            $schema = $draft->schema;
            if (!$schema->isEmpty()) {
                $schemas[] = $schema;
            }
        }
        try {
            return (new MappingSchemaExtractor())->extract($schemas);
        } catch (\RuntimeException $error) {
            throw new ToolException(implode(', ', $input->paths) . ': ' . $error->getMessage(), ToolException::EXIT_INVALID_INPUT, $error);
        }
    }
}

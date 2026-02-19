<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

final class XmlMergeService
{
    private const int DEFAULT_MAX_MAPPER_XML_BYTES = 10485760; // 10 MiB

    /** @var array<string, true> */
    private const STATEMENT_TAGS = [
        'select' => true,
        'insert' => true,
        'update' => true,
        'delete' => true,
    ];

    /**
     * @param list<string> $files
     */
    public function mergeFiles(array $files, bool $failOnConflict = true): XmlMergeResult
    {
        if ($files === []) {
            throw new \InvalidArgumentException('XML file list must not be empty');
        }

        $maxBytes = $this->maxMapperXmlBytes();
        $fileSignatures = $this->captureXmlFileSignatures($files, $maxBytes);

        /** @var array<string, array{doc:\DOMDocument, root:\DOMElement, index:array<string,array{node:\DOMElement, kind:string, id:string, type:string, source:string}>}> $states */
        $states = [];
        /** @var array<string, string> $origins */
        $origins = [];
        /** @var array<string, XmlMergeOrigin> $originEntries */
        $originEntries = [];
        /** @var list<XmlMergeConflict> $conflicts */
        $conflicts = [];

        foreach ($files as $file) {
            $this->revalidateXmlFileBeforeLoad($file, $fileSignatures[$file] ?? null, $maxBytes);
            $xml = @file_get_contents($file);
            if (!is_string($xml)) {
                throw new \RuntimeException("Failed to read XML file: {$file}");
            }
            $size = strlen($xml);
            if ($size > $maxBytes) {
                throw new \RuntimeException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes): {$file}");
            }

            $doc = new \DOMDocument('1.0', 'UTF-8');
            $doc->preserveWhiteSpace = false;
            $doc->formatOutput = true;
            // Defense-in-depth: avoid any DTD/entity related behavior regardless of environment defaults.
            $doc->resolveExternals = false;
            $doc->substituteEntities = false;
            $doc->validateOnParse = false;
            if ($doc->loadXML($xml, \LIBXML_NOBLANKS | \LIBXML_NONET) === false) {
                throw new \RuntimeException("Failed to parse XML: {$file}");
            }
            if ($doc->doctype !== null) {
                throw new \RuntimeException("DOCTYPE is not allowed in mapper XML: {$file}");
            }

            $root = $doc->documentElement;
            if (!$root instanceof \DOMElement || strtolower($root->tagName) !== 'mapper') {
                throw new \RuntimeException("Root <mapper> is required: {$file}");
            }

            $mapperKey = $this->mapperKey($root, $file);
            if (!isset($states[$mapperKey])) {
                $stateDoc = new \DOMDocument('1.0', 'UTF-8');
                $stateDoc->preserveWhiteSpace = false;
                $stateDoc->formatOutput = true;
                $importedRoot = $stateDoc->importNode($root, false);
                if (!$importedRoot instanceof \DOMElement) {
                    throw new \RuntimeException("Failed to create merged mapper root: {$file}");
                }
                $stateDoc->appendChild($importedRoot);
                $states[$mapperKey] = [
                    'doc' => $stateDoc,
                    'root' => $importedRoot,
                    'index' => [],
                ];
            }

            $state = $states[$mapperKey];
            $targetDoc = $state['doc'];
            $targetRoot = $state['root'];
            $index = $state['index'];

            // Last wins for mapper-level attributes (namespace/interface/classPrefix/etc.).
            $this->copyRootAttributes($root, $targetRoot);
            $this->setOrigin($origins, $originEntries, $mapperKey, 'mapper', null, $file);

            foreach ($this->elementChildren($root) as $incomingChild) {
                $this->mergeChildNode(
                    $targetDoc,
                    $targetRoot,
                    $incomingChild,
                    $mapperKey,
                    $file,
                    $index,
                    $origins,
                    $originEntries,
                    $conflicts
                );
            }

            $states[$mapperKey] = [
                'doc' => $targetDoc,
                'root' => $targetRoot,
                'index' => $index,
            ];
        }

        /** @var array<string, string> $merged */
        $merged = [];
        foreach ($states as $mapperKey => $state) {
            $xml = $state['doc']->saveXML();
            $merged[$mapperKey] = $xml === false ? '' : $xml;
        }
        ksort($merged, \SORT_STRING);
        ksort($originEntries, \SORT_STRING);

        $result = new XmlMergeResult($files, $merged, $origins, $conflicts, array_values($originEntries));
        if ($failOnConflict && $result->hasConflicts()) {
            throw new XmlMergeException($result->conflicts);
        }
        return $result;
    }

    /**
     * @param list<string> $files
     * @return array<string, array{dev:int,ino:int,hash:string}>
     */
    private function captureXmlFileSignatures(array $files, int $maxBytes): array
    {
        $signatures = [];
        foreach ($files as $file) {
            $signatures[$file] = $this->readXmlFileSignature($file, 'validation', $maxBytes);
        }
        return $signatures;
    }

    /**
     * @param array{dev:int,ino:int,hash:string}|null $expected
     */
    private function revalidateXmlFileBeforeLoad(string $file, ?array $expected, int $maxBytes): void
    {
        if ($expected === null) {
            throw new \RuntimeException("Missing XML file validation state: {$file}");
        }

        $actual = $this->readXmlFileSignature($file, 'before-load', $maxBytes);
        if ($actual['dev'] !== $expected['dev']
            || $actual['ino'] !== $expected['ino']
            || $actual['hash'] !== $expected['hash']) {
            throw new \RuntimeException("XML file changed after validation: {$file}");
        }
    }

    /**
     * @return array{dev:int,ino:int,hash:string}
     */
    private function readXmlFileSignature(string $file, string $phase, int $maxBytes): array
    {
        clearstatcache(true, $file);

        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException("XML file is not readable ({$phase}): {$file}");
        }

        $real = realpath($file);
        if ($real === false || !is_file($real) || $real !== $file) {
            throw new \RuntimeException("XML file changed after validation: {$file}");
        }

        $size = @filesize($file);
        if ($size !== false && $size > $maxBytes) {
            throw new \RuntimeException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes): {$file}");
        }

        $stat = @stat($file);
        if ($stat === false) {
            throw new \RuntimeException("Failed to stat XML file ({$phase}): {$file}");
        }

        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new \RuntimeException("Failed to hash XML file ({$phase}): {$file}");
        }

        return [
            'dev' => (int)$stat['dev'],
            'ino' => (int)$stat['ino'],
            'hash' => $hash,
        ];
    }

    private function maxMapperXmlBytes(): int
    {
        $raw = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        if ($raw === false) {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        $value = (int)$raw;
        if ($value <= 0) {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        return $value;
    }

    private function mapperKey(\DOMElement $root, string $file): string
    {
        $namespace = trim($root->getAttribute('namespace'));
        if ($namespace !== '') {
            return $namespace;
        }

        $interface = trim($root->getAttribute('interface'));
        if ($interface !== '') {
            return $interface;
        }

        return $file;
    }

    /**
     * @return list<\DOMElement>
     */
    private function elementChildren(\DOMElement $root): array
    {
        $items = [];
        foreach ($root->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $items[] = $node;
            }
        }
        return $items;
    }

    /**
     * @return array{kind:string, id:string, type:string}|null
     */
    private function nodeMeta(\DOMElement $node): ?array
    {
        $tag = strtolower($node->tagName);
        $id = trim($node->getAttribute('id'));
        if ($id === '') {
            return null;
        }

        if (isset(self::STATEMENT_TAGS[$tag])) {
            return [
                'kind' => 'statement',
                'id' => $id,
                'type' => $tag,
            ];
        }

        if ($tag === 'resultmap') {
            return [
                'kind' => 'resultMap',
                'id' => $id,
                'type' => 'resultMap',
            ];
        }

        if ($tag === 'sql') {
            return [
                'kind' => 'sql',
                'id' => $id,
                'type' => 'sql',
            ];
        }

        return null;
    }

    private function indexKey(string $kind, string $id): string
    {
        return $kind . ':' . $id;
    }

    private function originKey(string $mapperKey, string $kind, ?string $id): string
    {
        if ($id === null) {
            return $mapperKey . '|' . $kind;
        }
        return $mapperKey . '|' . $kind . '|' . $id;
    }

    private function copyRootAttributes(\DOMElement $incomingRoot, \DOMElement $targetRoot): void
    {
        foreach ($incomingRoot->attributes as $attr) {
            if (!$attr instanceof \DOMAttr) {
                continue;
            }
            $targetRoot->setAttribute($attr->name, $attr->value);
        }
    }

    /**
     * @param array<string,array{node:\DOMElement, kind:string, id:string, type:string, source:string}> $index
     * @param array<string,string> $origins
     * @param array<string, XmlMergeOrigin> $originEntries
     * @param list<XmlMergeConflict> $conflicts
     */
    private function mergeChildNode(
        \DOMDocument $targetDoc,
        \DOMElement $targetRoot,
        \DOMElement $incomingChild,
        string $mapperKey,
        string $sourceFile,
        array &$index,
        array &$origins,
        array &$originEntries,
        array &$conflicts
    ): void {
        $meta = $this->nodeMeta($incomingChild);
        $imported = $targetDoc->importNode($incomingChild, true);
        if (!$imported instanceof \DOMElement) {
            return;
        }

        if ($meta === null) {
            $targetRoot->appendChild($imported);
            return;
        }

        $indexKey = $this->indexKey($meta['kind'], $meta['id']);
        if (!isset($index[$indexKey])) {
            $targetRoot->appendChild($imported);
            $index[$indexKey] = [
                'node' => $imported,
                'kind' => $meta['kind'],
                'id' => $meta['id'],
                'type' => $meta['type'],
                'source' => $sourceFile,
            ];
            $this->setOrigin($origins, $originEntries, $mapperKey, $meta['kind'], $meta['id'], $sourceFile);
            return;
        }

        $current = $index[$indexKey];
        if ($current['type'] !== $meta['type']) {
            $message = sprintf(
                'Type conflict for %s:%s in mapper %s (%s vs %s), current=%s incoming=%s',
                $meta['kind'],
                $meta['id'],
                $mapperKey,
                $current['type'],
                $meta['type'],
                $current['source'],
                $sourceFile
            );
            $conflicts[] = new XmlMergeConflict(
                'type_mismatch',
                $mapperKey,
                $meta['kind'],
                $meta['id'],
                $current['type'],
                $meta['type'],
                $current['source'],
                $sourceFile,
                $message
            );
            return;
        }

        $targetRoot->replaceChild($imported, $current['node']);
        $index[$indexKey] = [
            'node' => $imported,
            'kind' => $meta['kind'],
            'id' => $meta['id'],
            'type' => $meta['type'],
            'source' => $sourceFile,
        ];
        $this->setOrigin($origins, $originEntries, $mapperKey, $meta['kind'], $meta['id'], $sourceFile);
    }

    /**
     * @param array<string,string> $origins
     * @param array<string, XmlMergeOrigin> $originEntries
     */
    private function setOrigin(
        array &$origins,
        array &$originEntries,
        string $mapperKey,
        string $kind,
        ?string $id,
        string $sourceFile
    ): void {
        $key = $this->originKey($mapperKey, $kind, $id);
        $origins[$key] = $sourceFile;
        $originEntries[$key] = new XmlMergeOrigin($mapperKey, $kind, $id, $sourceFile);
    }
}

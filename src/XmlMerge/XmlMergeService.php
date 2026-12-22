<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperFactory;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Util\LocalPath;

/** @phpstan-type ElementIndex array<string, array{type:string, nodes:non-empty-array<string,\DOMElement>}> */
final class XmlMergeService
{
    /** @var array<string, true> */
    private const STATEMENT_TAGS = [
        'select' => true,
        'insert' => true,
        'update' => true,
        'delete' => true,
    ];

    /**
     * @param list<string> $files Canonical paths in merge order. A repeated path keeps its last position.
     */
    public function mergeFiles(array $files, bool $failOnConflict = true): XmlMergeResult
    {
        if ($files === []) {
            throw new \InvalidArgumentException('XML file list must not be empty');
        }

        $maxBytes = MapperXmlDocument::maxBytes();
        $fileSignatures = $this->captureXmlFileSignatures($files, $maxBytes);

        /** @var array<array-key, array{doc:\DOMDocument, root:\DOMElement, index:ElementIndex}> $states */
        $states = [];
        $mapperKeyByFile = [];
        /** @var array<string, XmlMergeOrigin> $origins */
        $origins = [];
        /** @var array<string, list<XmlMergeOrigin>> $repeatedOrigins */
        $repeatedOrigins = [];
        /** @var list<XmlMergeConflict> $conflicts */
        $conflicts = [];

        foreach ($fileSignatures as $file => $signature) {
            $xml = $this->readValidatedXmlFile($file, $signature, $maxBytes);
            try {
                $root = MapperXmlDocument::root($xml, preserveCdata: true);
                $children = MapperXmlDocument::elements($root);
            } catch (MappingException $error) {
                throw new XmlInputException($file, $xml, $error);
            }

            $mapperKey = $this->mapperKey($root, $file);
            $mapperKeyByFile[$file] = $mapperKey;
            if (!isset($states[$mapperKey])) {
                $stateDoc = new \DOMDocument('1.0', 'UTF-8');
                // Pretty-printing would insert whitespace between adjacent includes.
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

            $mergedRoot = $states[$mapperKey]['root'];
            $this->copyRootAttributes($root, $mergedRoot);
            // A fragment keyed by its interface can inherit an earlier namespace.
            if ($root->hasAttribute('namespace') || !$mergedRoot->hasAttribute('namespace')) {
                $origins[XmlMergeOrigin::key($mapperKey, 'mapper')] = new XmlMergeOrigin(
                    $mapperKey, 'mapper', null, $file, line: $root->getLineNo(),
                );
            }
            foreach ($children as $incomingChild) {
                $this->mergeChildNode(
                    $states[$mapperKey]['doc'],
                    $states[$mapperKey]['root'],
                    $incomingChild,
                    $mapperKey,
                    $file,
                    $states[$mapperKey]['index'],
                    $origins,
                    $repeatedOrigins,
                    $conflicts,
                );
            }
        }

        /** @var array<string, string> $merged */
        $merged = [];
        foreach ($states as $mapperKey => $state) {
            $xml = $state['doc']->saveXML();
            if ($xml === false) {
                throw new \RuntimeException("Failed to serialize merged XML: {$mapperKey}");
            }
            $merged[$mapperKey] = $xml;
        }
        ksort($merged, \SORT_STRING);
        ksort($origins, \SORT_STRING);

        $result = new XmlMergeResult($mapperKeyByFile, $merged, $origins, $conflicts, $repeatedOrigins);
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
            if (isset($signatures[$file])) {
                // Move the original signature so overlapping inputs cannot apply the same XML twice.
                $signature = $signatures[$file];
                unset($signatures[$file]);
                $signatures[$file] = $signature;
                continue;
            }
            $identity = $this->fileIdentity($file, 'validation', $maxBytes);
            $hash = @hash_file('sha256', $file);
            if ($hash === false) {
                throw new \RuntimeException("Failed to hash XML file: {$file}");
            }
            $signatures[$file] = $identity + ['hash' => $hash];
        }
        return $signatures;
    }

    /** @param array{dev:int,ino:int,hash:string} $expected */
    private function readValidatedXmlFile(string $file, array $expected, int $maxBytes): string
    {
        $actual = $this->fileIdentity($file, 'before-load', $maxBytes);
        if ($actual['dev'] !== $expected['dev'] || $actual['ino'] !== $expected['ino']) {
            throw new \RuntimeException("XML file changed after validation: {$file}");
        }
        // Verify the bytes we pass to DOM, without opening the path again after the check.
        $xml = MapperXmlDocument::readFile($file);
        if (hash('sha256', $xml) !== $expected['hash']) {
            throw new \RuntimeException("XML file changed after validation: {$file}");
        }
        return $xml;
    }

    /** @return array{dev:int,ino:int} */
    private function fileIdentity(string $file, string $phase, int $maxBytes): array
    {
        if (!LocalPath::isLocal($file)) {
            throw new \RuntimeException("Expected a local XML file ({$phase})");
        }
        clearstatcache(true, $file);

        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException("XML file is not readable ({$phase}): {$file}");
        }

        $real = LocalPath::resolve($file);
        if ($real === false || !is_file($real) || $real !== $file) {
            throw new \RuntimeException("XML file changed after validation: {$file}");
        }

        $stat = @stat($file);
        if ($stat === false) {
            throw new \RuntimeException("Failed to stat XML file ({$phase}): {$file}");
        }
        $size = $stat['size'];
        if ($size > $maxBytes) {
            throw new \RuntimeException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes): {$file}");
        }
        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    private function mapperKey(\DOMElement $root, string $file): string
    {
        $namespace = MapperFactory::normalizeNamespace($root->getAttribute('namespace'));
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
     * @return array{kind:string, id:string, type:string, profile?:?string}|null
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
                'profile' => $node->hasAttribute('profile') ? trim($node->getAttribute('profile')) : null,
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

    private function copyRootAttributes(\DOMElement $incomingRoot, \DOMElement $targetRoot): void
    {
        foreach ($incomingRoot->attributes as $attr) {
            $targetRoot->setAttributeNS($attr->namespaceURI, $attr->nodeName, $attr->value);
        }
    }

    /**
     * @param ElementIndex $index
     * @param array<string, XmlMergeOrigin> $origins
     * @param array<string, list<XmlMergeOrigin>> $repeatedOrigins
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
        array &$repeatedOrigins,
        array &$conflicts
    ): void {
        $meta = $this->nodeMeta($incomingChild);
        $imported = $targetDoc->importNode($incomingChild, true);
        if (!$imported instanceof \DOMElement) {
            throw new \RuntimeException("Failed to import <{$incomingChild->tagName}> from {$sourceFile}");
        }

        if ($meta === null) {
            // Track locations independently of replacement. Only statement, sql and resultMap
            // declarations can override one another. The compiler checks other duplicates.
            $kind = $incomingChild->tagName;
            $id = $incomingChild->getAttribute('id');
            if ($id !== '' && in_array($kind, ['embeddableMap', 'propertyMap', 'writeMap', 'criteria', 'projection', 'pagination'], true)) {
                $key = XmlMergeOrigin::key($mapperKey, $kind, $id);
                $origin = new XmlMergeOrigin(
                    $mapperKey, $kind, $id, $sourceFile, line: $incomingChild->getLineNo(),
                    memberLines: $this->memberLines($incomingChild),
                );
                if (isset($origins[$key])) {
                    $repeatedOrigins[$key] ??= [$origins[$key]];
                    $repeatedOrigins[$key][] = $origin;
                }
                $origins[$key] = $origin;
            }
            $targetRoot->appendChild($imported);
            return;
        }

        // Profiles keep independent SQL, but a method has one operation across all profiles.
        $profile = $meta['profile'] ?? null;
        $groupKey = XmlMergeOrigin::key($mapperKey, $meta['kind'], $meta['id']);
        $key = $profile === null ? $groupKey : XmlMergeOrigin::key($mapperKey, $meta['kind'], $meta['id'], $profile);
        $group = $index[$groupKey] ?? null;
        if ($group !== null && $group['type'] !== $meta['type']) {
            $current = $origins[$key] ?? $origins[array_key_first($group['nodes'])];
            $message = sprintf(
                'Type conflict for %s:%s in mapper %s (%s vs %s), current=%s incoming=%s',
                $meta['kind'],
                $meta['id'],
                $mapperKey,
                $group['type'],
                $meta['type'],
                $current->sourceFile,
                $sourceFile
            );
            $conflicts[] = new XmlMergeConflict(
                'type_mismatch',
                $mapperKey,
                $meta['kind'],
                $meta['id'],
                $group['type'],
                $meta['type'],
                $current->sourceFile,
                $sourceFile,
                $message,
                $profile,
            );
            return;
        }

        $nodes = $group['nodes'] ?? [];
        if (isset($nodes[$key])) {
            $targetRoot->replaceChild($imported, $nodes[$key]);
        } else {
            $targetRoot->appendChild($imported);
        }
        $nodes[$key] = $imported;
        $index[$groupKey] = ['type' => $meta['type'], 'nodes' => $nodes];
        $origins[$key] = new XmlMergeOrigin(
            $mapperKey, $meta['kind'], $meta['id'], $sourceFile, $profile, $incomingChild->getLineNo(),
            $meta['kind'] === 'resultMap' ? $this->memberLines($incomingChild) : [],
        );
    }

    /** @return list<int> Serializing XML folds newlines between attributes but preserves element order. */
    private function memberLines(\DOMElement $definition): array
    {
        $lines = [];
        foreach ($definition->getElementsByTagName('*') as $member) {
            $lines[] = $member->getLineNo();
        }
        return $lines;
    }
}

<?php
declare(strict_types=1);

namespace Archetype\XmlMerge;

use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperFactory;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlFile;

/**
 * @phpstan-type MapperState array{
 *     doc:\DOMDocument, root:\DOMElement,
 *     nodes:array<string,\DOMElement>, statements:array<array-key,array{type:string,first:string}>,
 *     origins:array<string,XmlMergeOrigin>, repeated:array<string,list<XmlMergeOrigin>>
 * }
 */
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

        $fileSignatures = $this->captureXmlFileSignatures($files);

        /** @var array<array-key, MapperState> $states */
        $states = [];
        $mapperKeyByFile = [];
        /** @var list<XmlMergeConflict> $conflicts */
        $conflicts = [];

        foreach ($fileSignatures as $file => $signature) {
            $xml = $signature->read();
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
                    'nodes' => [],
                    'statements' => [],
                    'origins' => [],
                    'repeated' => [],
                ];
            }

            $mergedRoot = $states[$mapperKey]['root'];
            $this->copyRootAttributes($root, $mergedRoot);
            // A fragment keyed by its interface can inherit an earlier namespace.
            if ($root->hasAttribute('namespace') || !$mergedRoot->hasAttribute('namespace')) {
                $states[$mapperKey]['origins']['mapper'] = new XmlMergeOrigin(
                    $mapperKey, 'mapper', null, $file, line: $root->getLineNo(),
                );
            }
            foreach ($children as $incomingChild) {
                $this->mergeChildNode($states[$mapperKey], $incomingChild, $mapperKey, $file, $conflicts);
            }
        }

        $merged = $origins = $repeatedOrigins = [];
        foreach ($states as $mapperKey => $state) {
            $xml = $state['doc']->saveXML();
            if ($xml === false) {
                throw new \RuntimeException("Failed to serialize merged XML: {$mapperKey}");
            }
            $merged[$mapperKey] = $xml;
            $origins[$mapperKey] = $state['origins'];
            if ($state['repeated'] !== []) {
                $repeatedOrigins[$mapperKey] = $state['repeated'];
            }
        }
        ksort($merged, \SORT_STRING);

        $result = new XmlMergeResult($mapperKeyByFile, $merged, $origins, $conflicts, $repeatedOrigins);
        if ($failOnConflict && $result->hasConflicts()) {
            throw new XmlMergeException($result->conflicts);
        }
        return $result;
    }

    /**
     * @param list<string> $files
     * @return array<string, MapperXmlFile>
     */
    private function captureXmlFileSignatures(array $files): array
    {
        $limit = MapperXmlDocument::maxBytes();
        $signatures = [];
        foreach ($files as $file) {
            // Reuse the first signature at the last occurrence of an overlapping input.
            $signature = $signatures[$file] ?? MapperXmlFile::capture($file, $limit);
            unset($signatures[$file]);
            $signatures[$file] = $signature;
        }
        return $signatures;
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
     * @param MapperState $state
     * @param list<XmlMergeConflict> $conflicts
     */
    private function mergeChildNode(
        array &$state,
        \DOMElement $incomingChild,
        string $mapperKey,
        string $sourceFile,
        array &$conflicts
    ): void {
        $meta = $this->nodeMeta($incomingChild);
        $targetRoot = $state['root'];
        $imported = $state['doc']->importNode($incomingChild, true);
        if (!$imported instanceof \DOMElement) {
            throw new \RuntimeException("Failed to import <{$incomingChild->tagName}> from {$sourceFile}");
        }

        if ($meta === null) {
            // Track locations independently of replacement. Only statement, sql and resultMap
            // declarations can override one another. The compiler checks other duplicates.
            $kind = $incomingChild->tagName;
            $id = $incomingChild->getAttribute('id');
            if ($id !== '' && in_array($kind, ['embeddableMap', 'propertyMap', 'writeMap', 'criteria', 'projection', 'pagination'], true)) {
                $key = XmlMergeOrigin::localKey($kind, $id);
                $origin = new XmlMergeOrigin(
                    $mapperKey, $kind, $id, $sourceFile, line: $incomingChild->getLineNo(),
                    memberLines: $this->memberLines($incomingChild),
                );
                if (isset($state['origins'][$key])) {
                    $state['repeated'][$key] ??= [$state['origins'][$key]];
                    $state['repeated'][$key][] = $origin;
                }
                $state['origins'][$key] = $origin;
            }
            $targetRoot->appendChild($imported);
            return;
        }

        $profile = $meta['profile'] ?? null;
        $key = XmlMergeOrigin::localKey($meta['kind'], $meta['id'], $profile);
        // Profiles have independent positions. The first position fixes the operation for the method.
        $method = null;
        if ($meta['kind'] === 'statement') {
            $method = $state['statements'][$meta['id']] ??= ['type' => $meta['type'], 'first' => $key];
        }
        if ($method !== null && $method['type'] !== $meta['type']) {
            $source = $state['origins'][$key] ?? $state['origins'][$method['first']];
            $message = sprintf(
                'Type conflict for %s:%s in mapper %s (%s vs %s), current=%s incoming=%s',
                $meta['kind'],
                $meta['id'],
                $mapperKey,
                $method['type'],
                $meta['type'],
                $source->sourceFile,
                $sourceFile
            );
            $conflicts[] = new XmlMergeConflict(
                'type_mismatch',
                $mapperKey,
                $meta['kind'],
                $meta['id'],
                $method['type'],
                $meta['type'],
                $source->sourceFile,
                $sourceFile,
                $message,
                $profile,
            );
            return;
        }

        if (isset($state['nodes'][$key])) {
            $targetRoot->replaceChild($imported, $state['nodes'][$key]);
        } else {
            $targetRoot->appendChild($imported);
        }
        $state['nodes'][$key] = $imported;
        $state['origins'][$key] = new XmlMergeOrigin(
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

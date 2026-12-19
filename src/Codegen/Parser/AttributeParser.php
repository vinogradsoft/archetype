<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;

final class AttributeParser
{
    private const array STATEMENT_ATTRIBUTES = [
        Select::class => StatementIr::KIND_SELECT,
        Insert::class => StatementIr::KIND_INSERT,
        Update::class => StatementIr::KIND_UPDATE,
        Delete::class => StatementIr::KIND_DELETE,
    ];

    private const string DYNAMIC_TAG_PATTERN = '/<(?:if|choose|where|set|trim|foreach|bind)(?=[\s\/>])/';

    public function parse(string $interfaceFqcn): MapperIr
    {
        return $this->parseDraft($interfaceFqcn)->validate();
    }

    public function parseDraft(string $interfaceFqcn, ?SqlTarget $dialect = null): MapperDraft
    {
        $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
        $ref = new \ReflectionClass($interfaceFqcn);
        $mapperAttrs = $ref->getAttributes(Mapper::class);
        if ($mapperAttrs === []) {
            throw new MapperParseException(
                "Missing #[Mapper] attribute on interface {$interfaceFqcn}"
            );
        }

        /** @var Mapper $mapperAttr */
        $mapperAttr = $mapperAttrs[0]->newInstance();

        $mapper = new MapperIr($mapperAttr->namespace);
        $mapper->setInterface($interface);
        $draft = new MapperDraft($mapper, dialect: $dialect);
        $this->collectInto($draft, $interfaceFqcn, $mapperAttr->client);
        return $draft;
    }

    /**
     * Add attribute-defined statements into an existing MapperIr.
     *
     * Used in hybrid mode: XML is parsed first (providing resultMaps, policies,
     * complex statements), then this method overlays simple CRUD statements
     * from PHP attributes. Duplicate statement IDs cause RuntimeException.
     */
    public function parseInto(
        MapperIr $mapper,
        string $interfaceFqcn,
        string $defaultClient = 'default',
    ): void {
        $draft = new MapperDraft($mapper);
        $this->collectInto($draft, $interfaceFqcn, $defaultClient);
        $draft->validate();
    }

    public function collectInto(
        MapperDraft $draft,
        string $interfaceFqcn,
        string $defaultClient = 'default',
    ): void {
        $mapper = $draft->mapper;
        $interface = $mapper->getInterface();
        if ($interface === null || $interface->name !== $interfaceFqcn) {
            $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
            $mapper->setInterface($interface);
        }

        $ref = new \ReflectionClass($interfaceFqcn);

        $builder = new StatementBuilder(new SqlNodeBuilder([], $draft->dialect?->syntax()));
        foreach ($ref->getMethods() as $method) {
            $name = $method->getName();
            $node = $this->statementNode($method, $defaultClient, $interface->methods[$name]->returnType, $draft->dialect);
            if ($node === null) {
                continue;
            }
            if ($mapper->getStatement($name) !== null) {
                throw new MapperParseException("Statement '{$name}' is already defined in XML, cannot redefine via attribute");
            }
            try {
                $statement = $builder->build($node, $mapper);
            } catch (MapperParseException $error) {
                throw new MapperParseException("{$interfaceFqcn}::{$name}() " . $error->getMessage(), 0, $error);
            }
            $mapper->addStatement($statement);
            if ($node->hasAttribute('lookup')) {
                $draft->addLookup($statement, $node->getAttribute('lookup'));
            }
        }
    }

    private function statementNode(
        \ReflectionMethod $method,
        string $defaultClient,
        SignatureTypeIr $return,
        ?SqlTarget $dialect,
    ): ?\DOMElement {
        $stmtAttr = null;
        $stmtKind = null;

        foreach (self::STATEMENT_ATTRIBUTES as $attrClass => $kind) {
            $attrs = $method->getAttributes($attrClass);
            if ($attrs !== []) {
                if ($stmtAttr !== null) {
                    throw new MapperParseException(
                        "Method {$method->getName()} has multiple statement attributes"
                    );
                }
                $stmtAttr = $attrs[0]->newInstance();
                $stmtKind = $kind;
            }
        }

        // Check for ResultMap without a statement attribute
        $resultMapAttrs = $method->getAttributes(ResultMap::class);
        if ($resultMapAttrs !== [] && $stmtKind !== StatementIr::KIND_SELECT) {
            if ($stmtAttr === null) {
                throw new MapperParseException(
                    "#[ResultMap] on method {$method->getName()} requires a #[Select] attribute"
                );
            }
            throw new MapperParseException(
                "#[ResultMap] on method {$method->getName()} is only allowed with #[Select]"
            );
        }

        if ($stmtAttr === null || $stmtKind === null) {
            return null;
        }

        $doc = new \DOMDocument();
        if (self::hasDynamicTags($stmtAttr->sql, $dialect)) {
            $previous = libxml_use_internal_errors(true);
            try {
                $loaded = $doc->loadXML("<{$stmtKind}>{$stmtAttr->sql}</{$stmtKind}>", LIBXML_NONET | LIBXML_NOCDATA);
                if (!$loaded || $doc->documentElement === null) {
                    throw new MapperParseException("Failed to parse dynamic SQL for {$method->getName()}");
                }
                $node = $doc->documentElement;
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
        } else {
            // Static SQL may contain literal < or & without XML escaping.
            $node = $doc->createElement($stmtKind);
            $doc->appendChild($node);
            $node->appendChild($doc->createTextNode($stmtAttr->sql));
        }

        $node->setAttribute('id', $method->getName());
        $node->setAttribute('client', $stmtAttr->client ?? $defaultClient);
        if ($stmtAttr instanceof Select) {
            if ($resultMapAttrs !== []) {
                $node->setAttribute('resultMap', $resultMapAttrs[0]->newInstance()->id);
            }
            $resultType = $stmtAttr->resultType;
            if ($resultType === null && $resultMapAttrs === [] && $return->builtin) {
                $resultType = $return->name;
            }
            if ($resultType !== null) {
                $node->setAttribute('resultType', $resultType);
            }
            if ($stmtAttr->lookup !== null) {
                $node->setAttribute('lookup', $stmtAttr->lookup);
            }
        }
        return $node;
    }

    private static function hasDynamicTags(string $sql, ?SqlTarget $dialect): bool
    {
        if (!str_contains($sql, '<')) {
            return false;
        }
        $found = false;
        SqlHelper::mapSqlCode($sql, static function (string $part) use (&$found): string {
            $found = $found || preg_match(self::DYNAMIC_TAG_PATTERN, $part) === 1;
            return $part;
        }, $dialect?->syntax()->lexerMode() ?? 'portable');
        return $found;
    }
}

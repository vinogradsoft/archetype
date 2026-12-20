<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;

final class AttributeParser
{
    private const array STATEMENT_ATTRIBUTES = [
        Select::class => StatementIr::KIND_SELECT,
        Insert::class => StatementIr::KIND_INSERT,
        Update::class => StatementIr::KIND_UPDATE,
        Delete::class => StatementIr::KIND_DELETE,
    ];

    private const string DYNAMIC_TAG_PATTERN = '/<(?:if|choose|where|set|trim|foreach|bind)(?=[\s\/>])/';

    public function parseDraft(string $interfaceFqcn, ?SqlDialect $dialect = null): MapperDraft
    {
        $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
        $ref = new \ReflectionClass($interfaceFqcn);
        $mapperAttrs = $ref->getAttributes(Mapper::class);
        if ($mapperAttrs === []) {
            throw new MappingException(
                "Missing #[Mapper] attribute on interface {$interfaceFqcn}"
            );
        }

        /** @var Mapper $mapperAttr */
        $mapperAttr = $mapperAttrs[0]->newInstance();

        try {
            $mapper = (new MapperFactory())->create($mapperAttr->namespace);
        } catch (MappingException $error) {
            throw new MappingException("{$interfaceFqcn} #[Mapper] " . $error->description, previous: $error);
        }
        $mapper->setInterface($interface);
        $draft = new MapperDraft($mapper, dialect: $dialect);
        $this->collectInto($draft, $interfaceFqcn, $mapperAttr->client);
        return $draft;
    }

    public function collectInto(
        MapperDraft $draft,
        string $interfaceFqcn,
        string $defaultClient = 'default',
    ): void {
        $draft->assertOpen();
        $mapper = $draft->mapper;
        $interface = $mapper->getInterface();
        if ($interface === null || $interface->name !== $interfaceFqcn) {
            $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
            $mapper->setInterface($interface);
        }

        $ref = new \ReflectionClass($interfaceFqcn);

        $builder = new StatementBuilder(new SqlNodeBuilder(dialect: $draft->dialect));
        foreach ($ref->getMethods() as $method) {
            $name = $method->getName();
            $node = $this->statementNode($method, $defaultClient, $interface->methods[$name]->returnType, $draft->dialect);
            if ($node === null) {
                continue;
            }
            if ($mapper->getStatement($name) !== null) {
                throw new MappingException(
                    "{$interfaceFqcn}::{$name}() Statement '{$name}' is already defined in XML, cannot redefine via attribute"
                );
            }
            try {
                $statement = $builder->build($node, $mapper);
            } catch (MappingException $error) {
                throw new MappingException("{$interfaceFqcn}::{$name}() " . $error->getMessage(), 0, $error);
            }
            $mapper->addStatement($statement);
        }
    }

    private function statementNode(
        \ReflectionMethod $method,
        string $defaultClient,
        SignatureTypeIr $return,
        ?SqlDialect $dialect,
    ): ?\DOMElement {
        $stmtAttr = null;
        $stmtKind = null;

        foreach (self::STATEMENT_ATTRIBUTES as $attrClass => $kind) {
            $attrs = $method->getAttributes($attrClass);
            if ($attrs !== []) {
                if ($stmtAttr !== null) {
                    throw new MappingException(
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
                throw new MappingException(
                    "#[ResultMap] on method {$method->getName()} requires a #[Select] attribute"
                );
            }
            throw new MappingException(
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
                    throw new MappingException("Failed to parse dynamic SQL for {$method->getName()}");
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

    private static function hasDynamicTags(string $sql, ?SqlDialect $dialect): bool
    {
        if (!str_contains($sql, '<')) {
            return false;
        }
        $found = false;
        SqlFragments::mapSqlCode($sql, static function (string $part) use (&$found): string {
            $found = $found || preg_match(self::DYNAMIC_TAG_PATTERN, $part) === 1;
            return $part;
        }, $dialect?->lexerMode() ?? 'portable');
        return $found;
    }
}

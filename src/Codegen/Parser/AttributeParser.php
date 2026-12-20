<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\InterfaceIr;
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

final class AttributeParser
{
    private const array STATEMENT_ATTRIBUTES = [
        Select::class => StatementIr::KIND_SELECT,
        Insert::class => StatementIr::KIND_INSERT,
        Update::class => StatementIr::KIND_UPDATE,
        Delete::class => StatementIr::KIND_DELETE,
    ];

    public function parseDraft(string $interfaceFqcn, ?SqlDialect $dialect = null): MapperDraft
    {
        $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
        $definition = self::mapperAttribute($interfaceFqcn)
            ?? throw new MappingException("Missing #[Mapper] attribute on interface {$interfaceFqcn}");
        try {
            $mapper = (new MapperFactory())->create($definition->namespace);
        } catch (MappingException $error) {
            throw self::mapperError($interfaceFqcn, $error);
        }
        $draft = new MapperDraft($mapper, dialect: $dialect);
        $this->addStatements($draft, $interface, $definition->client);
        return $draft;
    }

    /** @internal Discovery needs the XML path before the inputs can be merged. */
    public static function mapperAttribute(string $interfaceFqcn): ?Mapper
    {
        $attributes = (new \ReflectionClass($interfaceFqcn))->getAttributes(Mapper::class);
        try {
            return $attributes === [] ? null : $attributes[0]->newInstance();
        } catch (\Error $error) {
            throw self::mapperError($interfaceFqcn, $error);
        }
    }

    private static function mapperError(string $interface, \Throwable $error): MappingException
    {
        return new MappingException("{$interface} #[Mapper] " . $error->getMessage(), previous: $error);
    }

    public function collectInto(
        MapperDraft $draft,
        string $interfaceFqcn,
        ?Mapper $definition = null,
    ): void {
        $draft->assertOpen();
        $interface = $draft->mapper->getInterface();
        if ($interface === null || $interface->name !== $interfaceFqcn) {
            $interface = (new InterfaceSignatureReader())->read($interfaceFqcn);
        }
        // XML owns the class names. A supplied #[Mapper] still has to be valid.
        $definition ??= self::mapperAttribute($interfaceFqcn);
        if ($definition !== null) {
            try {
                (new MapperFactory())->validateNamespace($definition->namespace);
            } catch (MappingException $error) {
                throw self::mapperError($interfaceFqcn, $error);
            }
        }
        $this->addStatements($draft, $interface, $definition->client ?? 'default');
    }

    private function addStatements(MapperDraft $draft, InterfaceIr $interface, string $defaultClient): void
    {
        $mapper = $draft->mapper;
        $mapper->setInterface($interface);
        $interfaceFqcn = $interface->name;
        $ref = new \ReflectionClass($interfaceFqcn);

        $builder = new StatementBuilder(new SqlNodeBuilder(dialect: $draft->dialect));
        foreach ($ref->getMethods() as $method) {
            $name = $method->getName();
            try {
                $node = $this->statementNode($method, $defaultClient, $interface->methods[$name]->returnType, $draft->dialect);
                if ($node === null) {
                    continue;
                }
                if ($mapper->getStatement($name) !== null) {
                    throw new MappingException("Statement '{$name}' is already defined in XML, cannot redefine via attribute");
                }
                $statement = $builder->build($node, $mapper);
            } catch (MappingException $error) {
                throw $error->inMethod($interfaceFqcn, $name);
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
                if ($stmtAttr !== null || count($attrs) > 1) {
                    throw new MappingException('Method has multiple statement attributes');
                }
                $stmtAttr = self::methodAttribute($attrs[0]);
                $stmtKind = $kind;
            }
        }

        $resultMapAttrs = $method->getAttributes(ResultMap::class);
        if (count($resultMapAttrs) > 1) {
            throw new MappingException('Method has multiple #[ResultMap] attributes');
        }
        if ($resultMapAttrs !== [] && $stmtKind !== StatementIr::KIND_SELECT) {
            throw new MappingException('#[ResultMap] requires a #[Select] attribute');
        }

        if ($stmtAttr === null || $stmtKind === null) {
            return null;
        }

        $doc = new \DOMDocument();
        if (SqlInstruction::hasMarkup($stmtAttr->sql, $dialect)) {
            $previous = libxml_use_internal_errors(true);
            try {
                libxml_clear_errors();
                $loaded = $doc->loadXML("<{$stmtKind}>{$stmtAttr->sql}</{$stmtKind}>", LIBXML_NONET | LIBXML_NOCDATA);
                if (!$loaded || $doc->documentElement === null) {
                    $detail = trim(libxml_get_errors()[0]->message ?? 'Invalid markup');
                    throw new MappingException("Failed to parse dynamic SQL ({$detail})");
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
                $node->setAttribute('resultMap', self::methodAttribute($resultMapAttrs[0])->id);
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

    /**
     * @template T of object
     * @param \ReflectionAttribute<T> $attribute
     * @return T
     */
    private static function methodAttribute(\ReflectionAttribute $attribute): object
    {
        try {
            return $attribute->newInstance();
        } catch (\Error $error) {
            throw new MappingException($error->getMessage(), previous: $error);
        }
    }
}

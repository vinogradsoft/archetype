<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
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

    private const string DYNAMIC_TAG_PATTERN = '/<(if|choose|where|set|trim|foreach|bind)\b/';

    public function parse(string $interfaceFqcn): MapperIr
    {
        if (!interface_exists($interfaceFqcn)) {
            throw new \RuntimeException("Interface not found: {$interfaceFqcn}");
        }

        $ref = new \ReflectionClass($interfaceFqcn);
        if (!$ref->isInterface()) {
            throw new \RuntimeException("Not an interface: {$interfaceFqcn}");
        }

        $mapperAttrs = $ref->getAttributes(Mapper::class);
        if ($mapperAttrs === []) {
            throw new \RuntimeException(
                "Missing #[Mapper] attribute on interface {$interfaceFqcn}"
            );
        }

        /** @var Mapper $mapperAttr */
        $mapperAttr = $mapperAttrs[0]->newInstance();

        $mapper = new MapperIr($mapperAttr->namespace);
        $mapper->setInterface($interfaceFqcn);
        $this->parseInto($mapper, $interfaceFqcn, $mapperAttr->client);

        return $mapper;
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
        if (!interface_exists($interfaceFqcn)) {
            throw new \RuntimeException("Interface not found: {$interfaceFqcn}");
        }

        $ref = new \ReflectionClass($interfaceFqcn);

        $mapperAttr = new Mapper(
            namespace: $mapper->getNamespace(),
            client: $defaultClient,
        );

        $sigReader = new InterfaceSignatureReader();
        $signatures = $sigReader->read($interfaceFqcn);
        $hadExistingDefinitions = $mapper->getStatements() !== []
            || $mapper->getResultMaps() !== []
            || $mapper->getEmbeddableMaps() !== []
            || $mapper->getPropertyMaps() !== []
            || $mapper->getWriteMaps() !== [];

        $seenIds = [];

        foreach ($ref->getMethods() as $method) {
            $methodName = $method->getName();

            // Check for duplicate with existing (e.g. XML-defined) statements
            $stmtAttr = null;
            foreach (self::STATEMENT_ATTRIBUTES as $attrClass => $kind) {
                $attrs = $method->getAttributes($attrClass);
                if ($attrs !== []) {
                    $stmtAttr = $attrs[0];
                    break;
                }
            }

            if ($stmtAttr !== null && $mapper->getStatement($methodName) !== null) {
                throw new \RuntimeException(
                    "Statement '{$methodName}' is already defined in XML, cannot redefine via attribute"
                );
            }

            $this->parseMethod($method, $mapperAttr, $mapper, $signatures, $seenIds);
        }

        if ($hadExistingDefinitions) {
            (new MapperValidator())->validate($mapper, $interfaceFqcn);
        }
    }

    /**
     * @param array<string, array{params:string[], paramTypes:array<string, array{type:?string, allowsNull:bool, builtin:bool}>, returnType:?string, returnAllowsNull:bool}> $signatures
     * @param array<string, true> $seenIds
     */
    private function parseMethod(
        \ReflectionMethod $method,
        Mapper $mapperAttr,
        MapperIr $mapper,
        array $signatures,
        array &$seenIds,
    ): void {
        $stmtAttr = null;
        $stmtKind = null;

        foreach (self::STATEMENT_ATTRIBUTES as $attrClass => $kind) {
            $attrs = $method->getAttributes($attrClass);
            if ($attrs !== []) {
                if ($stmtAttr !== null) {
                    throw new \RuntimeException(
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
                throw new \RuntimeException(
                    "#[ResultMap] on method {$method->getName()} requires a #[Select] attribute"
                );
            }
            throw new \RuntimeException(
                "#[ResultMap] on method {$method->getName()} is only allowed with #[Select]"
            );
        }

        if ($stmtAttr === null) {
            return;
        }

        $methodName = $method->getName();

        if (isset($seenIds[$methodName])) {
            throw new \RuntimeException("Duplicate statement id: {$methodName}");
        }
        $seenIds[$methodName] = true;

        $rawSql = $stmtAttr->sql;
        $sql = SqlTextProcessor::normalizeWhitespace($rawSql);

        // Determine client
        $client = $stmtAttr->client ?? $mapperAttr->client;

        // Determine resultMapId
        $resultMapId = null;
        if ($resultMapAttrs !== []) {
            /** @var ResultMap $resultMapInst */
            $resultMapInst = $resultMapAttrs[0]->newInstance();
            $resultMapId = $resultMapInst->id;
        }

        // Detect dynamic SQL
        $hasDynamic = (bool) preg_match(self::DYNAMIC_TAG_PATTERN, $rawSql);

        if ($hasDynamic) {
            $nodeBuilder = $this->createStandaloneSqlNodeBuilder();
            $sqlNodes = $nodeBuilder->buildSqlNodesFromString($rawSql);
            [$nodeParams, $textParams, $testParams, $foreachCollections, $bindNames, $bindParams] =
                $nodeBuilder->collectSqlNodeParams($sqlNodes);

            $statement = new StatementIr($stmtKind, $methodName, $sql, $client, $resultMapId);
            $statement->setSqlNodes($sqlNodes);

            if ($testParams !== []) {
                $statement->setTestParams($testParams);
            }
            if ($foreachCollections !== []) {
                $statement->setForeachCollections($foreachCollections);
            }
            if ($bindNames !== []) {
                $statement->setBindNames($bindNames);
                $statement->setBindParams($bindParams);
            }
            if ($textParams !== []) {
                $statement->setTextParams($textParams);
            }

            // For dynamic SQL, params come from the node analysis
            $allParams = array_values(array_unique([...$nodeParams, ...$testParams, ...$foreachCollections, ...$bindParams]));
            foreach ($allParams as $index => $name) {
                $statement->addParam(new ParamIr($name, $index + 1));
            }

            // Set paramOrder for dynamic SQL
            $statement->setParamOrder($nodeParams);
        } else {
            $params = SqlTextProcessor::extractParams($sql);
            $textParams = SqlTextProcessor::extractTextParams($sql);

            $statement = new StatementIr($stmtKind, $methodName, $sql, $client, $resultMapId);

            foreach ($params as $index => $name) {
                $statement->addParam(new ParamIr($name, $index + 1));
            }

            if ($textParams !== []) {
                $statement->setTextParams($textParams);
            }
        }

        // Set return type from interface signature
        $sig = $signatures[$methodName] ?? null;
        if ($sig !== null && $sig['returnType'] !== null) {
            $statement->setReturnType($sig['returnType'], $sig['returnAllowsNull']);
        }

        // Set selectResultType if specified
        if ($stmtKind === StatementIr::KIND_SELECT && $stmtAttr instanceof Select && $stmtAttr->resultType !== null) {
            $statement->setSelectResultType($stmtAttr->resultType);
        } elseif ($stmtKind === StatementIr::KIND_SELECT && $resultMapId === null && $sig !== null) {
            $inferredResultType = $this->inferSelectResultTypeFromSignature($sig['returnType'] ?? null);
            if ($inferredResultType !== null) {
                $statement->setSelectResultType($inferredResultType);
            }
        }

        $mapper->addStatement($statement);
    }

    private function createStandaloneSqlNodeBuilder(): SqlNodeBuilder
    {
        return new SqlNodeBuilder(
            [],
            static fn(string $text): SqlTextNode => new SqlTextNode(
                SqlTextProcessor::convertPlaceholders($text),
                SqlTextProcessor::extractParams($text),
                SqlTextProcessor::extractTextParams($text),
            ),
        );
    }

    private function inferSelectResultTypeFromSignature(?string $returnType): ?string
    {
        if ($returnType === null) {
            return null;
        }

        return in_array($returnType, ['int', 'float', 'string', 'bool', 'array'], true)
            ? $returnType
            : null;
    }
}

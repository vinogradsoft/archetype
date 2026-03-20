<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCacheContractValidator;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class L2CollectionCacheContractValidatorTest extends TestCase
{
    public function testValidatorAcceptsDynamicFieldsWhenLookupProvidesOldKey(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsDynamicFieldsWithRuntimeFieldsGuard(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsGraphFieldsWithRuntimeFieldsGuard(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields-guarded.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsOwnerDynamicFieldsWithRuntimeFieldsGuard(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-guarded.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsOwnerDynamicUpdateWhenOwnerLookupProvidesOldKey(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-lookup.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsOwnerDynamicUpdateWhenWhereOldKeyProvidesOldKey(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-where.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsOwnerCurrentKeyWhenRelationPropertyComesOnlyFromWriteMap(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-write-map.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsWriteMapWhereOldKeyAcrossAliasMismatch(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsTargetCurrentKeyWhenRelationPropertyComesOnlyFromWriteMap(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-write-map.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorAcceptsObjectPrefixedWriteMapWhereOldKeyWithSnakeCaseTokens(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-object-where.xml')
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);

        $this->addToAssertionCount(1);
    }

    public function testValidatorRejectsStaticWriteMapPhysicalKeyMutationWithoutOldKeySource(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-physical-mutation.xml')
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleWriteMapPhysicalMutationCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic current key."
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);
    }

    public function testValidatorRejectsUnrecoverableTargetReparentWithoutOldKeySource(): void
    {
        $parser = new MapperXmlParser();
        $mapper = $parser->parseFile(
            $this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-unrecoverable-reparent.xml')
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleUnrecoverableReparentCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic current key."
        );

        $this->validator()->assertDeterministicMutationContracts($mapper);
    }

    private function validator(): L2CollectionCacheContractValidator
    {
        $context = new GeneratorContext();

        return new L2CollectionCacheContractValidator(
            $context,
            new L2CollectionCachePlanner($context)
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);

        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

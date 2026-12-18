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
    public static function validMappings(): iterable
    {
        yield 'dynamic-fields' => ['dynamic-fields'];
        yield 'dynamic-fields-guarded' => ['dynamic-fields-guarded'];
        yield 'graph-fields-guarded' => ['graph-fields-guarded'];
        yield 'owner-dynamic-guarded' => ['owner-dynamic-guarded'];
        yield 'owner-dynamic-lookup' => ['owner-dynamic-lookup'];
        yield 'owner-dynamic-where' => ['owner-dynamic-where'];
        yield 'owner-write-map' => ['owner-write-map'];
        yield 'write-map-alias-where' => ['write-map-alias-where'];
        yield 'target-write-map' => ['target-write-map'];
        yield 'write-map-object-where' => ['write-map-object-where'];
    }

    /** @dataProvider validMappings */
    public function testValidatorAcceptsDeterministicMutations(string $fixture): void
    {
        $this->validateFixture($fixture);
        $this->addToAssertionCount(1);
    }

    public function testValidatorRejectsStaticWriteMapPhysicalKeyMutationWithoutOldKeySource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleWriteMapPhysicalMutationCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic current key."
        );

        $this->validateFixture('write-map-physical-mutation');
    }

    public function testValidatorRejectsUnrecoverableTargetReparentWithoutOldKeySource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleUnrecoverableReparentCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic current key."
        );

        $this->validateFixture('unrecoverable-reparent');
    }

    private function validateFixture(string $fixture): void
    {
        $mapper = (new MapperXmlParser())->parseFile(
            dirname(__DIR__) . "/fixtures/xml/codegen/codegen-post-select-collection-cache-{$fixture}.xml"
        );
        $context = new GeneratorContext();
        $plan = (new L2CollectionCachePlanner($context))->plan($mapper);
        (new L2CollectionCacheContractValidator($context))->assertDeterministicMutationContracts($mapper, $plan);
    }
}

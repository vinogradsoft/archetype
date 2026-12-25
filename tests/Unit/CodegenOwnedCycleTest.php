<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenOwnedCycleTest extends TestCase
{
    public function testAnOwnedEdgeAddedAfterPartialValidationCanCloseACycle(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/ownership/relation-ownership-owned-cycle.xml'));
        $parser = new MapperXmlParser();
        $compiler = new MappingCompiler();
        $complete = $parser->parseDraft($xml);
        $draft = $parser->parseDraft(preg_replace('~<association\s+property="owner"[^>]*/>~', '', $xml));
        $snapshot = $compiler->validateDraft($draft);
        self::assertFalse($snapshot->getResultMap('GroupMap')->hasRelations());

        $owner = $complete->mapper->getResultMap('GroupMap')->getAssociations()[0];
        $draft->mapper->getResultMap('GroupMap')->addAssociation($owner);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Cyclic owned relation: UserMap -> GroupMap -> UserMap');
        $compiler->compileDraft($draft);
    }

    public function testOwnedSelectCycleIsRejected(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/ownership/relation-ownership-owned-cycle.xml');
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents($path));
        foreach ([
            fn() => $compiler->validateFile($path),
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
        ] as $compile) {
            try {
                $compile();
                self::fail('An owned cycle cannot be cut by a read boundary');
            } catch (MappingException $error) {
                self::assertStringContainsString('Cyclic owned relation: UserMap -> GroupMap -> UserMap', $error->description);
                self::assertSame('resultMap', $error->definitionKind);
                self::assertSame('GroupMap', $error->definitionId);
                self::assertSame('owner', $error->definitionProperty);
                self::assertSame(18, $error->xmlLine);
            }
        }
    }
}

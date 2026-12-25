<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenContractSnapshotTest extends TestCase
{
    /**
     * @return array<string, array{0:string,1:string,2:string}>
     */
    public function contractCases(): array
    {
        return [
            'v1-user-mapper' => [
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserMapper.php',
                '32ae35361f622a8fbb50aa08dcc40728bb7246067cd86335f40b68dbdde4d47e',
            ],
            'v1-user-data-access' => [
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '6b602f87207dea2d4925bd5bc56b0ed8604ebb13a6be879d4bdf31e05e25e73c',
            ],
            'v1-post-mapper' => [
                'tests/fixtures/xml/domain/post.xml',
                'Archetype/V1/Post/PostMapper.php',
                'dcfd83f0402b3ca1153c648601a92e362bef5a0b176fc956fa1b51880674e39a',
            ],
            'v1-comment-mapper' => [
                'tests/fixtures/xml/domain/comment.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                '2a2b4fef0c1b1bc1fc05e1cfa0feb8757b9887683dc17bf23db2d962ae4419af',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                'c751d96e1ecc0fedcbd19c276f242e932c575d0562cf814e64d440fcecf66e38',
            ],
            'soft-delete-data-access' => [
                'tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml',
                'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php',
                '5d5dafb5569d270e16ba89cc4b7440207c8bd72040bb2257e8fe4a490b08e073',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                '1826bf7b7957ff6b36c832f6c95a3b5a5b1f85f820882d2e8f5e7a4070f3cc4b',
            ],
        ];
    }

    /**
     * @dataProvider contractCases
     */
    public function testGeneratedCodeHashMatchesContractSnapshot(
        string $xmlPath,
        string $generatedPath,
        string $expectedSha256
    ): void {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path($xmlPath);

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();
        $this->assertArrayHasKey($generatedPath, $files, "Generated file not found: {$generatedPath}");

        $actualSha256 = hash('sha256', $files[$generatedPath]);
        $this->assertSame(
            $expectedSha256,
            $actualSha256,
            "Contract snapshot hash mismatch for {$generatedPath}. Update snapshot intentionally if this change is expected."
        );
    }
}

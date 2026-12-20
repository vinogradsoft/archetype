<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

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
                '59b510e347fef40a3c8d32b37fb875f7623cdbcd0daa2d0f84c9fb2690d048c3',
            ],
            'v1-user-data-access' => [
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '6b602f87207dea2d4925bd5bc56b0ed8604ebb13a6be879d4bdf31e05e25e73c',
            ],
            'v1-post-mapper' => [
                'tests/fixtures/xml/domain/post.xml',
                'Archetype/V1/Post/PostMapper.php',
                '01235234a32e20b3310208eeca63336163d40a61b87891e6e60b270faa795ac6',
            ],
            'v1-comment-mapper' => [
                'tests/fixtures/xml/domain/comment.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                '0b660d1e065a5fc3f1c28973fed17b6877a87d830b840ddaeffa4a78a746b8cf',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                '95acd552d8e007e9f7070f379ace0a4c007de2a4200c153685c665cc993db586',
            ],
            'soft-delete-data-access' => [
                'tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml',
                'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php',
                '6fa98cda3f01a252c9f4c4075ffa1ca60678f373c416c6537c74ab8bf8360ae1',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                '3d3f3caf40362c3ec6b4b0dc43593197f68ae993fcb897665700008c40a134a6',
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
        $path = $this->rootPath($xmlPath);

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

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

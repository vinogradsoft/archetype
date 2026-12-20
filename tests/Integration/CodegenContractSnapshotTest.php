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
                '1a91c17069786377051a826ccf13cf5ebe89eeca1fb4adf81433772de6f88623',
            ],
            'v1-user-data-access' => [
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '6b602f87207dea2d4925bd5bc56b0ed8604ebb13a6be879d4bdf31e05e25e73c',
            ],
            'v1-post-mapper' => [
                'tests/fixtures/xml/domain/post.xml',
                'Archetype/V1/Post/PostMapper.php',
                '098ca78bbc105e6fcd4fd5f23f60de505ac45781be598c9df055277f4d172b1f',
            ],
            'v1-comment-mapper' => [
                'tests/fixtures/xml/domain/comment.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                'd9a564dba0e1b08814774de3cf96aa6fb32a48c5a8291f1db9a1335989ff86d4',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                '76584bcf14b2936e4ae0f7b6f7f500226e72bbed16be3ecc7b3e71866ec77826',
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

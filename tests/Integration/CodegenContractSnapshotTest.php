<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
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
                'docs/specs/v1/user-domain.xml',
                'Archetype/V1/User/UserMapper.php',
                '00c1a9109c93b2b62a51b16f8bcfea7a7c426a0400ab02043f51ced1c0d21a0d',
            ],
            'v1-user-data-access' => [
                'docs/specs/v1/user-domain.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '3f34b46a9e8348af6d1dcccb6a1332a8244e70ac0737ff8c700468f0a8a07613',
            ],
            'v1-post-mapper' => [
                'docs/specs/v1/post-domain.xml',
                'Archetype/V1/Post/PostMapper.php',
                'c50635282dcf391a31ee937cedf27e4ec76ed0ccf23d17a9cfacd2fc2d296eac',
            ],
            'v1-comment-mapper' => [
                'docs/specs/v1/comment-domain.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                'fa28290e6a2c2bbc2172fb37d4be683fa17d37b427eef12793aa1c8cadf31ea0',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                'a8762103a72708d3e0e2721c0647b8745856d8e8772f7708bd34e7b9acefb1df',
            ],
            'soft-delete-data-access' => [
                'tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml',
                'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php',
                'e73b9c74044e25fecaa32854d0da499a9460f10345355683b6f3ea0efc03bb32',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                'e665b495e7addbca591e25227c55619987a72297f11d4458e9d83ffdfc64c645',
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
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath($xmlPath);

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);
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

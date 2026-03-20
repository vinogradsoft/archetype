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
                '4a3d727e188826049078dbbcb1274291040f1021014cb25bf73b0ac4d25394bc',
            ],
            'v1-user-data-access' => [
                'docs/specs/v1/user-domain.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '3f34b46a9e8348af6d1dcccb6a1332a8244e70ac0737ff8c700468f0a8a07613',
            ],
            'v1-post-mapper' => [
                'docs/specs/v1/post-domain.xml',
                'Archetype/V1/Post/PostMapper.php',
                'e62040f3657a777734987cd0d4b708a7778410c6072ed4dbea5154d99560c4d0',
            ],
            'v1-comment-mapper' => [
                'docs/specs/v1/comment-domain.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                'c035777be498a1533cd58378091da81ef42764e67b18c8e4508b61662969087d',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                '0f33c6c1a0ea77ebd6cb4439e569f6d8555dc0c40c5a5cbb5108fb4d194f7cde',
            ],
            'soft-delete-data-access' => [
                'tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml',
                'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php',
                'e73b9c74044e25fecaa32854d0da499a9460f10345355683b6f3ea0efc03bb32',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                '571db1745f79cd045a0da9abcbb5152281100e0028d5678f79b0b57cce4c153c',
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

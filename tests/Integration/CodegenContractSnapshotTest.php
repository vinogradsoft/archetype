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
                'fbf94155dbe133234015b82a763f8c2a71c63e652d192489de020819cd43ef7a',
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
                'd4cc432c36bc30d568e94df8ab7c5bd9f19350527d13d90195c767de4c2ee1b5',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                '28d163b1999806b92227bffbf2bac075b00f896773f500bbc07c28ee056863b0',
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

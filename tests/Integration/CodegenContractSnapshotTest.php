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
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserMapper.php',
                'f2c8a06133a9599ed8e127381170c4c2a9fec7021ff054a48511c16b18a9dacc',
            ],
            'v1-user-data-access' => [
                'tests/fixtures/xml/domain/user.xml',
                'Archetype/V1/User/UserDataAccess.php',
                '86e5f7b8eac9c2904eefa042a4e9f31a7ba7eafd49c422736a6dfab04cb8cd2e',
            ],
            'v1-post-mapper' => [
                'tests/fixtures/xml/domain/post.xml',
                'Archetype/V1/Post/PostMapper.php',
                '0a9e851590f5610020646199c50479ead99c6d9cc6052225763babfca55f6ed4',
            ],
            'v1-comment-mapper' => [
                'tests/fixtures/xml/domain/comment.xml',
                'Archetype/V1/Comment/CommentMapper.php',
                '240c004701338c81359159721c1e4680756dde1b0b23464ba76c62dffd109200',
            ],
            'criteria-mapper' => [
                'tests/fixtures/xml/codegen/codegen-criteria.xml',
                'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaMapper.php',
                '2f94e6401707e3a5292e94ad1fd9ff48da15d68d668e2f9c4329f0f051807dde',
            ],
            'soft-delete-data-access' => [
                'tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml',
                'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php',
                'd7e4c6a21e0628a73b08f1788407c68a51a47e78b294e3afd8b166c63b90446b',
            ],
            'result-cache-data-access' => [
                'tests/fixtures/xml/codegen/codegen-user-cache.xml',
                'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php',
                '8afcaafd1b0e54733f070f3ced5ee90b27f71bb4b73dc5933c24c0bc7151f2d3',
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

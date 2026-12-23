<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Tool\MappingInput;
use Archetype\Tool\ToolException;
use Archetype\Util\LocalPath;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

/** @group security */
final class LocalPathTest extends TestCase
{
    public function testDirectoryEntryStripsOnlyNativeTrailingSeparatorsAndDotComponents(): void
    {
        self::assertSame('dir' . DIRECTORY_SEPARATOR . 'leaf.', LocalPath::directoryEntry('dir/leaf.'));
        self::assertSame('', LocalPath::directoryEntry('/.'));
        self::assertSame('leaf', LocalPath::directoryEntry('leaf//.//./'));
        self::assertSame('leaf.', LocalPath::directoryEntry('leaf./'));
        self::assertSame('..', LocalPath::directoryEntry('../.'));
        self::assertSame('.', LocalPath::directoryEntry('./'));
        self::assertSame('dir' . DIRECTORY_SEPARATOR . 'leaf', LocalPath::directoryEntry('dir/leaf'));
        self::assertSame(DIRECTORY_SEPARATOR === '/' ? 'leaf\\.' : 'leaf', LocalPath::directoryEntry('leaf\\./'));
    }

    /** @dataProvider invalidNames */
    public function testRejectsNonLocalNamesBeforeFilesystemAccess(string $name): void
    {
        self::assertFalse(LocalPath::isLocal($name));
        self::assertFalse(LocalPath::isRelative($name));
        self::assertFalse(LocalPath::isAbsolute($name));
        self::assertFalse(LocalPath::resolve($name));
        self::assertFalse(LocalPath::read($name));
    }

    public static function invalidNames(): iterable
    {
        foreach ([
            '', "dir\0name", 'file:///sample.xml', 'FiLe:sample.xml', 'data:,sample', 'php://memory',
            'https://example.invalid/sample.xml', 'a+b.c-1://name', 'C:relative', 'x://test', 'file:/sample',
            '//server/share', '\\\\server\\share', '/\\server/share', '\\/server/share',
        ] as $name) {
            yield [$name];
        }
    }

    public function testLocalNamesCanBeRelativeOrAbsolute(): void
    {
        foreach (['0', 'a', './mapper.xml', 'a/b', 'a\\b', '../mappers/a.xml', 'папка с пробелами', 'dir/name:1'] as $name) {
            self::assertTrue(LocalPath::isRelative($name), $name);
            self::assertFalse(LocalPath::isAbsolute($name), $name);
        }
        foreach (['/', '/a', '\\a', 'C:/src', 'd:\\src'] as $name) {
            self::assertTrue(LocalPath::isLocal($name), $name);
            self::assertFalse(LocalPath::isRelative($name), $name);
        }
        self::assertTrue(LocalPath::isAbsolute(__DIR__));
        self::assertFalse(LocalPath::isAbsolute('\\a'));
        self::assertSame(DIRECTORY_SEPARATOR === '/', LocalPath::isAbsolute('/a'));
        self::assertSame(DIRECTORY_SEPARATOR === '\\', LocalPath::isAbsolute('d:\\src'));
        self::assertFalse(LocalPath::read(__DIR__));
        self::assertFalse(LocalPath::read(__FILE__ . '/missing'));
        self::assertSame('<?php', LocalPath::read(__FILE__, 5));
        self::assertSame(file_get_contents(__FILE__), LocalPath::read(__FILE__));
    }

    public function testCanonicalRootsUseDirectoryBoundaries(): void
    {
        $dir = dirname(__FILE__);
        self::assertTrue(LocalPath::contains($dir, $dir));
        self::assertTrue(LocalPath::contains($dir, $dir . DIRECTORY_SEPARATOR));
        self::assertTrue(LocalPath::contains($dir . DIRECTORY_SEPARATOR, __FILE__));
        self::assertTrue(LocalPath::contains(DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR . 'demo'));
        self::assertFalse(LocalPath::contains('Root', 'root' . DIRECTORY_SEPARATOR . 'file'));
        self::assertFalse(LocalPath::contains($dir, $dir . '-other' . DIRECTORY_SEPARATOR . 'file'));
        self::assertFalse(LocalPath::contains($dir, dirname($dir)));
    }

    public function testCompilerRejectsUriEvenForAnExistingFile(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Failed to read XML file');
        (new MappingCompiler())->validateFile('file://' . __FILE__);
    }

    public function testXmlMergeRejectsNulBeforeFileMetadataChecks(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Expected a local XML file');
        (new XmlMergeService())->mergeFiles([__FILE__ . "\0"]);
    }

    public function testHybridReferenceCannotLeaveRootThroughParentComponent(): void
    {
        $root = realpath(__DIR__);
        self::assertIsString($root);
        $input = new MappingInput([$root]);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('escapes input root');
        $input->addHybridXml($root, '../../phpunit.xml.dist', 'Demo');
    }

    public function testHybridReferenceMustBeRelative(): void
    {
        $root = realpath(__DIR__);
        self::assertIsString($root);
        $input = new MappingInput([$root]);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Expected a relative XML path');
        $input->addHybridXml($root, 'file:///sample.xml', 'Demo');
    }
}

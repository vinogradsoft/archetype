<?php
declare(strict_types=1);

namespace Test\Unit;

use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;

final class GeneratedClassSourceTest extends TestCase
{
    public function testMatchesTheWholeNameAndStopsBeforeTheNextPrivateMethod(): void
    {
        $source = new GeneratedClassSource(<<<'PHP'
            <?php
            class Reader
            {
                public function readAll() {}
                public function read() { return 42; }
                private function hidden() {}
            }
            PHP, 'Reader');

        self::assertSame('public function read() { return 42; }', $source->publicMethod('read'));
        self::assertSame('private function hidden() {}', $source->privateMethod('hidden'));
        self::assertTrue($source->hasMethod('hidden'));
        self::assertFalse($source->hasMethod('readA'));
    }

    public function testRejectsAPublicMethodWhenInspectingAPrivateHelper(): void
    {
        $source = new GeneratedClassSource('<?php class Reader { public function read() {} }', 'Reader');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Reader::read');
        $source->privateMethod('read');
    }

    public function testSelectsOnlyTheDeclaringClassInTheRequestedNamespace(): void
    {
        $source = new GeneratedClassSource(<<<'PHP'
            <?php
            namespace Other { class Reader { public function read() {} } }
            namespace App {
                class ParentReader { public function read() {} }
                class Reader extends ParentReader {
                    public function factory() {
                        return new class { public function read() {} };
                    }
                    public function read() { return 7; }
                }
            }
            PHP, 'App\Reader');

        self::assertSame('public function read() { return 7; }', $source->publicMethod('read'));
    }

    public function testPreservesTheOriginalBytesOfTheLastMethod(): void
    {
        $method = str_replace("\n", "\r\n", <<<'PHP'
            #[Example]
                public function read(): string
                {
                    $sql = static function () {
                        return "SELECT '}' AS marker, '{' AS other, '}' AS last";
                    };
                    return $sql();
                }
            PHP);
        $source = new GeneratedClassSource("<?php\nnamespace App;\n// чтение\nclass Reader {\n    $method\n}\n", '\App\Reader');

        self::assertSame($method, $source->publicMethod('read'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTargets(): iterable
    {
        yield 'wrong class' => ['class Other { public function read() {} }'];
        yield 'only inherited' => ['class Base { public function read() {} } class Reader extends Base {}'];
        yield 'only nested' => ['class Reader { function make() { return new class { function read() {} }; } }'];
        yield 'wrong visibility' => ['class Reader { private function read() {} }'];
        yield 'prefix only' => ['class Reader { public function readAll() {} }'];
        yield 'duplicate method' => ['class Reader { public function read() {} private function read() {} }'];
        yield 'duplicate class' => ['class Reader {} class Reader { public function read() {} }'];
        yield 'invalid PHP' => ['class Reader { public function read() {'];
    }

    /** @dataProvider invalidTargets */
    public function testErrorsIdentifyTheRequestedClassAndMethod(string $declarations): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('App\Reader::read');

        (new GeneratedClassSource("<?php namespace App; $declarations", 'App\Reader'))->publicMethod('read');
    }
}

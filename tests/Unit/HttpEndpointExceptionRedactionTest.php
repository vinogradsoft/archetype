<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use Archetype\Database\ExceptionMessageSanitizer;
use PHPUnit\Framework\TestCase;

/** @group security */
final class HttpEndpointExceptionRedactionTest extends TestCase
{
    public static function ambiguousUris(): iterable
    {
        yield 'missing scheme' => ['demo:sample@api.example.test'];
        yield 'missing authority' => ['http:/demo:sample@api.example.test'];
        yield 'ambiguous authority' => ['https://demo:sam/ple@api.example.test'];
    }

    public function testAmbiguousPathIsHiddenButAnOrdinaryEndpointRemainsRecognizable(): void
    {
        self::assertSame('<redacted>',
            ExceptionMessageSanitizer::redactUriForExceptionMessage('https://demo/part@api.example.test'));
        self::assertSame('https://api.example.test:8443/path',
            ExceptionMessageSanitizer::redactUriForExceptionMessage('https://demo:sample@api.example.test:8443/path?k=v#f'));
    }

    /** @dataProvider ambiguousUris */
    public function testMalformedUriIsOmittedFromBothValidationAndTransportErrors(string $uri): void
    {
        $uri .= '?token=example#part';
        self::assertSame('HTTP request failed (<redacted>): invalid <redacted>',
            ExceptionMessageSanitizer::transportError("invalid {$uri}", $uri));
        $registry = new ClientRegistry();
        $registry->registerHttp('profiles', ['base_uri' => $uri]);
        try {
            $registry->get('profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('demo', $e->getMessage());
            self::assertStringNotContainsString('sample', $e->getMessage());
            self::assertStringNotContainsString('token=', $e->getMessage());
        }
    }

    public function testHttpEndpointValidationRedactsUserinfoAndQuery(): void
    {
        $registry = new ClientRegistry();
        $registry->registerHttp('profiles', [
            'base_uri' => 'ftp://user:pass@api.example.test/path?token=secret#frag',
        ]);

        try {
            $registry->get('profiles');
            self::fail('Expected exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('must be absolute http(s) URI', $e->getMessage());
            self::assertStringNotContainsString('user:pass', $e->getMessage());
            self::assertStringNotContainsString('token=secret', $e->getMessage());
            self::assertStringNotContainsString('#frag', $e->getMessage());
        }
    }
}


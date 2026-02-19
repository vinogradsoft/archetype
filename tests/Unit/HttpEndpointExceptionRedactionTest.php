<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class HttpEndpointExceptionRedactionTest extends TestCase
{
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


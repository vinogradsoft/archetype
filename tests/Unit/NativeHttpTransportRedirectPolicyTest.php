<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\NativeHttpTransport;
use PHPUnit\Framework\TestCase;

/** @group security */
final class NativeHttpTransportRedirectPolicyTest extends TestCase
{
    public function testPerformerPreservesTextZeroAndCannotTurnFalseIntoAnEmptyBody(): void
    {
        $transport = new NativeHttpTransport(static fn() => ['statusCode' => 200, 'body' => '0']);
        self::assertSame('0', $transport->postJson('https://example.test', [], '{}', 1.0)->body);

        $failed = new NativeHttpTransport(static fn() => ['statusCode' => 200, 'body' => false]);
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('$body');
        $failed->postJson('https://example.test', [], '{}', 1.0);
    }

    public function testCurlTransportDisablesRedirectFollowingAndHttpErrors(): void
    {
        $capturedUri = '';
        $capturedOptions = [];

        $transport = new NativeHttpTransport(
            curlPerformer: static function (string $uri, array $options) use (&$capturedUri, &$capturedOptions): array {
                $capturedUri = $uri;
                $capturedOptions = $options;

                return [
                    'statusCode' => 200,
                    'body' => '{"ok":true}',
                ];
            }
        );

        $response = $transport->postJson(
            'https://example.test/select',
            ['Accept' => 'application/json'],
            '{}',
            1.0
        );

        self::assertSame(200, $response->statusCode);
        self::assertSame('{"ok":true}', $response->body);
        self::assertSame('https://example.test/select', $capturedUri);
        self::assertTrue((bool)($capturedOptions[CURLOPT_POST] ?? false));
        self::assertTrue((bool)($capturedOptions[CURLOPT_RETURNTRANSFER] ?? false));
        self::assertFalse((bool)($capturedOptions[CURLOPT_FOLLOWLOCATION] ?? true));
        self::assertSame(0, $capturedOptions[CURLOPT_MAXREDIRS] ?? null);
        self::assertFalse((bool)($capturedOptions[CURLOPT_FAILONERROR] ?? true));
        self::assertTrue((bool)($capturedOptions[CURLOPT_SSL_VERIFYPEER] ?? false));
        self::assertSame(2, $capturedOptions[CURLOPT_SSL_VERIFYHOST] ?? null);
        self::assertSame(['Accept: application/json'], $capturedOptions[CURLOPT_HTTPHEADER] ?? null);
    }

    public function testCrLfInHeaderValueIsRejected(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static fn (string $uri, array $options): array => [
                'statusCode' => 200,
                'body' => '{"ok":true}',
            ]
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('value contains forbidden characters');

        $transport->postJson(
            'https://example.test/select',
            ['X-Test' => "ok\r\nInjected: true"],
            '{}',
            1.0
        );
    }

    public function testInvalidHeaderNameIsRejected(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static fn (string $uri, array $options): array => [
                'statusCode' => 200,
                'body' => '{"ok":true}',
            ]
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('contains invalid characters');

        $transport->postJson(
            'https://example.test/select',
            ['X-Test:Injected' => 'value'],
            '{}',
            1.0
        );
    }

    public function testHeaderNameWithLeadingWhitespaceIsRejected(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static function (): array {
                self::fail('cURL performer must not be invoked for invalid header name');
            }
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must not contain leading/trailing whitespace');

        $transport->postJson(
            'https://example.test/select',
            [' X-Test' => 'value'],
            '{}',
            1.0
        );
    }

    public function testTransportFailureMessageIsSanitizedAndUriIsRedacted(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static fn (string $uri, array $options): array => throw new \RuntimeException(
                'boom for ' . $uri . "\n" . 'token=secret'
            )
        );

        try {
            $transport->postJson(
                'https://example.test/select?token=secret',
                ['Accept' => 'application/json'],
                '{}',
                1.0
            );
            self::fail('Expected runtime exception.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('HTTP request failed (https://example.test/select):', $e->getMessage());
            self::assertStringNotContainsString('token=secret', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
            self::assertStringContainsString('\\n', $e->getMessage());
        }
    }

    public function testRejectsNonHttpSchemesBeforeCurlExecution(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static function (): array {
                self::fail('cURL performer must not be invoked for non-http URI scheme');
            }
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('supports only absolute http(s) URIs');

        $transport->postJson(
            'file:///etc/passwd',
            ['Accept' => 'application/json'],
            '{}',
            1.0
        );
    }

    public function testRejectsUrisWithoutSchemeBeforeCurlExecution(): void
    {
        $transport = new NativeHttpTransport(
            curlPerformer: static function (): array {
                self::fail('cURL performer must not be invoked for URI without scheme');
            }
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('supports only absolute http(s) URIs');

        $transport->postJson(
            'example.test/select',
            ['Accept' => 'application/json'],
            '{}',
            1.0
        );
    }
}

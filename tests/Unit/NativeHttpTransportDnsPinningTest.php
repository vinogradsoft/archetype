<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\NativeHttpTransport;
use Archetype\Database\ObjectHttpTransportBridge;
use PHPUnit\Framework\TestCase;

/** @group security */
final class NativeHttpTransportDnsPinningTest extends TestCase
{
    public static function destinations(): iterable
    {
        $ip = '93.184.216.34';
        yield 'HTTPS' => ['https://api.example.test/select', [$ip], 'api.example.test:443:' . $ip];
        yield 'internal hyphen' => ['https://api-1.example.test/select', [$ip], 'api-1.example.test:443:' . $ip];
        yield 'explicit port' => ['https://API.example.test:8443/select', [$ip], 'api.example.test:8443:' . $ip];
        yield 'HTTP' => ['http://api.example.test/select', [$ip], 'api.example.test:80:' . $ip];
        yield 'literal' => ["https://{$ip}/select", [$ip], "{$ip}:443:{$ip}"];
        yield 'multiple addresses' => [
            'https://api.example.test/select', [$ip, '2606:2800:220:1:248:1893:25c8:1946'],
            'api.example.test:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946',
        ];
    }

    /** @dataProvider destinations */
    public function testAddressListIsSpecificToOneRequest(string $uri, array $ips, string $entry): void
    {
        $calls = [];
        $transport = new NativeHttpTransport(static function (string $target, array $options) use (&$calls): array {
            $calls[] = [$target, $options];
            return ['statusCode' => 200, 'body' => '{}'];
        });
        $transport->postJson($uri, [], '{}', 1.0, $ips);
        $transport->postForm($uri, [], ['grant_type' => 'client_credentials'], 1.0, $ips);
        $transport->postJson($uri, [], '{}', 1.0);

        foreach ([$calls[0], $calls[1]] as [$target, $options]) {
            self::assertSame($uri, $target);
            self::assertSame([$entry], $options[CURLOPT_RESOLVE]);
            self::assertSame('', $options[CURLOPT_PROXY]);
            self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
            self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
            self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        }
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $calls[2][1]);
        self::assertArrayNotHasKey(CURLOPT_PROXY, $calls[2][1]);
    }

    public function testAnEmptyOrInvalidListCannotDelegateAddressSelection(): void
    {
        $calls = 0;
        $transport = new NativeHttpTransport(static function () use (&$calls): never {
            ++$calls;
            throw new \LogicException('Unexpected request');
        });
        foreach ([[], ['bad'], ['93.184.216.34', 'bad'], ['1.1.1.1']] as $ips) {
            try {
                $transport->postJson('https://93.184.216.34/select', [], '{}', 1.0, $ips);
                self::fail('Expected rejection of an invalid destination');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Invalid pinned', $e->getMessage());
            }
        }
        try {
            $transport->postForm('https://auth.example.test/token', [], [], 1.0, ['bad']);
            self::fail('Expected rejection of an invalid address');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Invalid pinned', $e->getMessage());
        }
        foreach (['-api.test', '+api.test', '*'] as $host) {
            try {
                $transport->postJson("https://{$host}/select", [], '{}', 1.0, ['93.184.216.34']);
                self::fail('Expected rejection before the cURL call');
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid pinned HTTP destination', $error->getMessage());
            }
        }
        self::assertSame(0, $calls);
    }

    public function testBridgeDoesNotSilentlyDropPinnedAddresses(): void
    {
        $legacy = new class {
            public int $calls = 0;
            public function post(): never { ++$this->calls; throw new \LogicException('Unexpected request'); }
        };
        $bridge = new ObjectHttpTransportBridge($legacy);
        foreach (['postJson' => '{}', 'postForm' => []] as $method => $body) {
            try {
                $bridge->$method('https://api.example.test/', [], $body, 1.0, ['93.184.216.34']);
                self::fail('The bridge cannot enforce pinning');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('IP pinning', $e->getMessage());
            }
        }
        self::assertSame(0, $legacy->calls);
    }
}

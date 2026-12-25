<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\Lock;
use Archetype\Cache\MemcachedConcurrentRegion;
use Archetype\Cache\MemcachedMetaClient;
use Archetype\Cache\RegionKeySpace;
use PHPUnit\Framework\TestCase;

/** @group security */
final class MemcachedMetaClientTest extends TestCase
{
    /** @return array{MemcachedMetaClient,resource} */
    private function connected(string $responses): array
    {
        $client = new MemcachedMetaClient(timeoutMs: 100, maxItemBytes: 512);
        $client->addServer('localhost');
        [$local, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_timeout($local, 0, 100_000);
        stream_set_timeout($peer, 0, 100_000);
        (new \ReflectionProperty($client, 'sockets'))->setValue($client, [$local]);
        fwrite($peer, $responses);
        return [$client, $peer];
    }

    public function testBinaryDataIsReadByLengthAndNeverDecodedByTheTransport(): void
    {
        $bytes = "line\r\n\0" . serialize(['key' => 1]);
        [$client, $peer] = $this->connected("VA " . strlen($bytes) . " f0 c42\r\n{$bytes}\r\nEN\r\n");
        self::assertSame($bytes, $client->get('a'));
        self::assertNull($client->get('b'));
        self::assertSame("mg a v f c\r\n", fgets($peer));
        self::assertSame("mg b v f c\r\n", fgets($peer));
    }

    public function testStoreAndAddDifferentiateAnExistingItemFromAProtocolFailure(): void
    {
        [$client, $peer] = $this->connected("HD\r\nNS\r\nNF\r\nNS\r\n");
        self::assertTrue($client->set('a', "a\0b"));
        self::assertFalse($client->set('a', 'new', 10, onlyIfAbsent: true));
        self::assertFalse($client->delete('missing'));
        self::assertSame("ms a 3 T0\r\n", fgets($peer));
        self::assertSame("a\0b\r\n", fgets($peer));
        self::assertSame("ms a 3 ME T10\r\n", fgets($peer));
        self::assertSame("new\r\n", fgets($peer));
        self::assertSame("md missing\r\n", fgets($peer));
        $this->expectException(\RuntimeException::class);
        $client->set('a', 'new');
    }

    public function testAProtocolErrorDoesNotReopenServerConfiguration(): void
    {
        [$client, $peer] = $this->connected("ERROR\r\n");
        try {
            $client->get('key');
            self::fail('Invalid response accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Memcached', $error->getMessage());
        }
        $this->expectException(\LogicException::class);
        $client->addServer('second');
    }

    public function testInvalidKeysAndOversizedItemsAreRejectedBeforeSending(): void
    {
        [$client, $peer] = $this->connected("EN\r\n");
        foreach (['', "a b", "a\nb", str_repeat('a', 251)] as $key) {
            try {
                $client->get($key);
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Invalid Memcached key.', $error->getMessage());
                continue;
            }
            self::fail('Expected a key error');
        }
        try {
            $client->set('big', str_repeat('a', 513));
            self::fail('Expected an item size error');
        } catch (\LengthException $error) {
            self::assertStringContainsString('size limit', $error->getMessage());
        }
        self::assertNull($client->get('valid'));
        self::assertSame("mg valid v f c\r\n", fgets($peer));
    }

    public static function invalidConfiguration(): iterable
    {
        yield 'timeout' => [0, 512, 'localhost', 11211];
        yield 'limit' => [100, 0, 'localhost', 11211];
        yield 'host' => [100, 512, 'memcached:11211', 11211];
        yield 'port' => [100, 512, 'localhost', 65536];
    }

    /** @dataProvider invalidConfiguration */
    public function testServerConfigurationIsCheckedWithoutOpeningASocket(int $timeout, int $size, string $host, int $port): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MemcachedMetaClient($timeout, $size))->addServer($host, $port);
    }

    public function testUnlockPreservesUnsignedCasAndNeverDeletesAReplacement(): void
    {
        [$client, $peer] = $this->connected("VA 7 f0 c18446744073709551615\r\n1:owner\r\nEX\r\nEN\r\n");
        $key = (new RegionKeySpace('entity', 'users', 'test'))->lockKey('1', 'item');
        $region = new MemcachedConcurrentRegion($client, 'users', 'entity', 'test');
        $region->unlock('item', new Lock('1:owner'));
        self::assertNull($client->get('next'));
        self::assertSame("mg {$key} v f c\r\n", fgets($peer));
        self::assertSame("md {$key} C18446744073709551615\r\n", fgets($peer));
        self::assertSame("mg next v f c\r\n", fgets($peer));
    }

    public function testUnlockSkipsTheDeleteForAnotherOwner(): void
    {
        [$client, $peer] = $this->connected("VA 7 f0 c41\r\n1:other\r\nEN\r\n");
        (new MemcachedConcurrentRegion($client, 'users', 'entity', 'test'))->unlock('item', new Lock('1:owner'));
        self::assertNull($client->get('next'));
        self::assertStringStartsWith('mg ', fgets($peer));
        self::assertSame("mg next v f c\r\n", fgets($peer));
    }

    public static function invalidResponses(): iterable
    {
        yield 'unsupported flags' => ["VA 1 f1 c5\r\n7\r\n"];
        yield 'too large' => ["VA 513 f0 c5\r\n"];
        yield 'short data' => ["VA 5 f0 c5\r\nA"];
        yield 'invalid line ending' => ["VA 1 f0 c5\r\nABC"];
        yield 'invalid CAS' => ["VA 1 f0 c123.0\r\n7\r\n"];
        yield 'CAS disabled' => ["VA 1 f0 c0\r\n7\r\n"];
        yield 'CAS out of range' => ["VA 1 f0 c18446744073709551616\r\n7\r\n"];
        yield 'server error' => ["SERVER_ERROR test\r\n"];
        yield 'truncated header' => ["EN\n"];
    }

    /** @dataProvider invalidResponses */
    public function testInvalidReplyClosesTheConnection(string $response): void
    {
        [$client, $peer] = $this->connected($response);
        stream_socket_shutdown($peer, STREAM_SHUT_WR);
        try {
            $client->get('entry');
        } catch (\RuntimeException $error) {
            self::assertSame("mg entry v f c\r\n", fgets($peer));
            self::assertFalse(fgets($peer));
            self::assertTrue(feof($peer));
            return;
        }
        self::fail('Invalid cache response accepted');
    }

    public static function regionOperations(): iterable
    {
        yield 'version' => ['', false];
        yield 'entry' => ["VA 1 f0 c1\r\n1\r\n", false];
        yield 'lock' => ['', true];
    }

    /** @dataProvider regionOperations */
    public function testRegionsRefuseForeignFlagsBeforeUsingTheValue(string $prefix, bool $unlock): void
    {
        [$client, $peer] = $this->connected($prefix . "VA 1 f2 c6\r\n7\r\n");
        $region = new MemcachedConcurrentRegion($client, 'users', 'entity', 'test');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Memcached');
        if ($unlock) {
            $region->unlock('item', new Lock('1:owner'));
        } else {
            $region->get('item');
        }
    }
}

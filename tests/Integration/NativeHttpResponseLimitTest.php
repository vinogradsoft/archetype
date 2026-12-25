<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Database\HttpResponseTooLarge;
use Archetype\Database\NativeHttpTransport;
use PHPUnit\Framework\TestCase;

/** @group security */
final class NativeHttpResponseLimitTest extends TestCase
{
    public function testRealCurlHandlesFixedAndChunkedResponsesAndRecoversAfterOverflow(): void
    {
        $cases = [];
        foreach (['postJson' => '{}', 'postForm' => ['q' => 'test']] as $method => $input) {
            foreach ([200, 503] as $status) {
                foreach ([false, true] as $chunked) {
                    // A successful response at the limit always follows an oversized one.
                    foreach (['Жabc', 'Жabcde', 'Жabcd'] as $body) {
                        $cases[] = [$method, $input, $status, $chunked, $body];
                    }
                }
            }
        }

        $server = <<<'PHP'
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            echo stream_socket_get_name($socket, false), "\n";
            foreach (json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR) as [, , $status, $chunked, $body]) {
                $client = stream_socket_accept($socket, 5);
                stream_set_timeout($client, 5);
                $length = 0;
                while (($line = fgets($client)) !== false && $line !== "\r\n") {
                    if (stripos($line, 'Content-Length:') === 0) {
                        $length = (int)substr($line, 15);
                    }
                }
                if ($length > 0) {
                    stream_get_contents($client, $length);
                }
                $headers = "HTTP/1.1 $status Test\r\nConnection: close\r\n";
                if ($chunked) {
                    $headers .= "Transfer-Encoding: chunked\r\n\r\n";
                    $parts = str_split($body, 2);
                    $body = '';
                    foreach ($parts as $part) {
                        $body .= dechex(strlen($part)) . "\r\n$part\r\n";
                    }
                    $body .= "0\r\n\r\n";
                } else {
                    $headers .= 'Content-Length: ' . strlen($body) . "\r\n\r\n";
                }
                fwrite($client, $headers . $body);
                fclose($client);
                echo ".";
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $server, json_encode($cases, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            $address = trim(fgets($pipes[1]));
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/D', $address);
            $transport = new NativeHttpTransport();
            foreach ($cases as [$method, $input, $status, $chunked, $body]) {
                try {
                    $response = $transport->$method("http://$address/", [], $input, 3.0, ['127.0.0.1'], 6);
                    self::assertLessThanOrEqual(6, strlen($body));
                    self::assertSame($status, $response->statusCode);
                    self::assertSame($body, $response->body);
                } catch (HttpResponseTooLarge $error) {
                    self::assertSame(7, strlen($body));
                    self::assertStringNotContainsString($body, $error->getMessage());
                }
            }
            self::assertSame(str_repeat('.', count($cases)), stream_get_contents($pipes[1]));
        } finally {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
        }
    }
}

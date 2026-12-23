<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** Minimal Memcached Meta transport for byte strings. Only RegionCodec interprets the payload. */
final class MemcachedMetaClient
{
    private const string GET_FLAGS = ' v f c';
    private ?int $serverCount = null;
    /** @var list<string> */
    private array $servers = [];
    /** @var array<int, resource> */
    private array $sockets = [];

    public function __construct(
        private readonly int $timeoutMs = 1000,
        private readonly int $maxItemBytes = 1_048_576,
    ) {
        if ($timeoutMs < 1 || $maxItemBytes < 1 || $maxItemBytes > 64 * 1024 * 1024) {
            throw new \InvalidArgumentException('Invalid Memcached timeout or item size limit.');
        }
    }

    /** All workers must configure the same ordered list before using the cache. */
    public function addServer(string $host, int $port = 11211): void
    {
        if (isset($this->serverCount)) {
            throw new \LogicException('Configure all Memcached servers before use.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = "[{$host}]";
        } elseif (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new \InvalidArgumentException('Invalid Memcached host.');
        }
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Invalid Memcached port.');
        }
        $this->servers[] = "tcp://{$host}:{$port}";
    }

    public function get(string $key): ?string
    {
        return $this->command('mg', $key, self::GET_FLAGS);
    }

    /** False means another client already owns the key. */
    public function set(string $key, string $bytes, int $lifetime = 0, bool $onlyIfAbsent = false): bool
    {
        $length = strlen($bytes);
        if ($length > $this->maxItemBytes) {
            throw new \LengthException('Memcached item exceeds the configured size limit.');
        }
        // The server treats expiration above 30 days as an absolute Unix timestamp.
        $ttl = $lifetime > 30 * 86400 ? time() + $lifetime : max(0, $lifetime);
        $mode = $onlyIfAbsent ? ' ME' : '';
        $reply = $this->command('ms', $key, " {$length}{$mode} T{$ttl}\r\n{$bytes}");
        if ($reply === null && !$onlyIfAbsent) {
            throw new \RuntimeException('Failed to store Memcached entry.');
        }
        return $reply !== null;
    }

    /** Compare the value, then ask the server to delete only that exact revision. */
    public function delete(string $key, ?string $owner = null): bool
    {
        $condition = '';
        if ($owner !== null) {
            $cas = null;
            if ($this->command('mg', $key, self::GET_FLAGS, $cas) !== $owner || $cas === null) {
                return false;
            }
            $condition = ' C' . $cas;
        }
        return $this->command('md', $key, $condition) !== null;
    }

    /**
     * A miss or a failed precondition returns null. Discard a failed connection,
     * as an incomplete reply cannot be reused and a write may already have succeeded.
     * @param 'mg'|'ms'|'md' $verb
     */
    private function command(string $verb, string $key, string $tail, ?string &$cas = null): ?string
    {
        if (preg_match('/\A[!-~]{1,250}\z/', $key) !== 1) {
            throw new \InvalidArgumentException('Invalid Memcached key.');
        }
        if ($this->servers === []) {
            throw new \RuntimeException('No Memcached servers configured.');
        }
        $count = $this->serverCount ??= count($this->servers);
        // Use the same positive hash range on 32-bit and 64-bit PHP.
        $server = $count === 1 ? 0 : hexdec(substr(hash('xxh3', $key), 0, 7)) % $count;
        $socket = $this->sockets[$server] ??= $this->connect($this->servers[$server]);
        try {
            $request = "{$verb} {$key}{$tail}\r\n";
            do {
                $sent = @fwrite($socket, $request);
                if ($sent === false || $sent === 0) {
                    throw new \RuntimeException('Cannot send Memcached command.');
                }
                $request = substr($request, $sent);
            } while ($request !== '');

            $header = @fgets($socket, 128);
            if ($header === false) {
                throw new \RuntimeException('Cannot read Memcached reply.');
            }
            if ($verb === 'mg') {
                return $header === "EN\r\n" ? null : $this->readValue($socket, $header, $cas);
            }
            if ($header === "HD\r\n") {
                return 'HD';
            }
            if ($verb === 'ms' ? $header === "NS\r\n" : in_array($header, ["NF\r\n", "EX\r\n"], true)) {
                return null;
            }
            throw new \RuntimeException('Unexpected Memcached reply.');
        } catch (\Throwable $error) {
            unset($this->sockets[$server]);
            fclose($socket);
            throw $error;
        }
    }

    /**
     * @param resource $socket
     * @param-out string $cas
     */
    private function readValue($socket, string $header, ?string &$cas): string
    {
        // Only uncompressed strings (flags zero). Keep the unsigned CAS token as decimal text.
        if (preg_match('/\AVA ([0-9]+) f0 c([1-9][0-9]{0,19})\r\n\z/', $header, $match) !== 1
            || (int)$match[1] > $this->maxItemBytes
            || (strlen($match[2]) === 20 && strcmp($match[2], '18446744073709551615') > 0)) {
            throw new \RuntimeException('Unsupported Memcached value header.');
        }
        $length = (int)$match[1] + 2;
        $data = @stream_get_contents($socket, $length);
        if ($data === false || strlen($data) !== $length || !str_ends_with($data, "\r\n")) {
            throw new \RuntimeException('Invalid Memcached value framing.');
        }
        $cas = $match[2];
        return substr($data, 0, -2);
    }

    /** @return resource */
    private function connect(string $address)
    {
        $socket = @stream_socket_client($address, timeout: $this->timeoutMs / 1000);
        if ($socket === false) {
            throw new \RuntimeException('Cannot connect to Memcached.');
        }
        if (!stream_set_timeout($socket, intdiv($this->timeoutMs, 1000), ($this->timeoutMs % 1000) * 1000)) {
            fclose($socket);
            throw new \RuntimeException('Cannot configure Memcached timeout.');
        }
        return $socket;
    }

    private function __clone() {}
}

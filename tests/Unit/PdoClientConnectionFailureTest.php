<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;

final class PdoClientConnectionFailureTest extends TestCase
{
    public function testConstructorFailureThrowsRuntimeException(): void
    {
        $this->expectException(\RuntimeException::class);

        new PdoClient(
            $this->dummyAccess(),
            pdoFactory: static function (): never {
                throw new \PDOException('connection refused');
            },
        );
    }

    public function testConstructorFailureMessageIsRedacted(): void
    {
        try {
            new PdoClient(
                $this->dummyAccess(),
                pdoFactory: static function (): never {
                    throw new \PDOException(
                        'SQLSTATE[HY000] connection failed: host=db.internal password=s3cret_val token=abc123xyz'
                    );
                },
            );
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            self::assertStringNotContainsString('s3cret_val', $msg);
            self::assertStringNotContainsString('abc123xyz', $msg);
            self::assertStringContainsString('password=<redacted>', $msg);
            self::assertStringContainsString('token=<redacted>', $msg);
        }
    }

    public function testConstructorFailureMessageIsSingleLine(): void
    {
        try {
            new PdoClient(
                $this->dummyAccess(),
                pdoFactory: static function (): never {
                    throw new \PDOException("line one\nline two\rline three");
                },
            );
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            self::assertStringNotContainsString("\n", $msg);
            self::assertStringNotContainsString("\r", $msg);
        }
    }

    public function testConstructorFailureMessageContainsConnectionName(): void
    {
        try {
            new PdoClient(
                $this->dummyAccess('my_db'),
                pdoFactory: static function (): never {
                    throw new \PDOException('connection refused');
                },
            );
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("'my_db'", $e->getMessage());
        }
    }

    public function testConstructorFailurePreservesOriginalAsPrevious(): void
    {
        $original = new \PDOException('original error');

        try {
            new PdoClient(
                $this->dummyAccess(),
                pdoFactory: static function () use ($original): never {
                    throw $original;
                },
            );
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame($original, $e->getPrevious());
        }
    }

    private function dummyAccess(string $connectionName = 'test'): AbstractPdoDatabaseAccess
    {
        return new class (['connection_name' => $connectionName]) extends AbstractPdoDatabaseAccess {
            public function getDsn(): string
            {
                return 'sqlite::memory:';
            }
        };
    }
}

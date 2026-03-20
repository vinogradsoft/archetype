<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Query\BindableQuery;
use PHPUnit\Framework\TestCase;

final class SqlHelperBindableQueryTest extends TestCase
{
    public function testExtractFromBindableQuery(): void
    {
        $query = $this->createBindableQuery('SELECT 1', ['__qb0' => 'val']);

        $result = SqlHelper::extractBindableQueryParams(['sub' => $query]);

        $this->assertSame(['__qb0' => 'val'], $result);
    }

    public function testExtractFromMixedParams(): void
    {
        $query = $this->createBindableQuery('SELECT 1', ['__qb0' => 42]);

        $result = SqlHelper::extractBindableQueryParams([
            'orderBy' => 'name ASC',
            'sub' => $query,
            'table' => 'users',
        ]);

        $this->assertSame(['__qb0' => 42], $result);
    }

    public function testExtractFromEmptyReturnsEmpty(): void
    {
        $this->assertSame([], SqlHelper::extractBindableQueryParams([]));
    }

    public function testExtractFromScalarOnlyReturnsEmpty(): void
    {
        $result = SqlHelper::extractBindableQueryParams([
            'a' => 'foo',
            'b' => 123,
        ]);

        $this->assertSame([], $result);
    }

    public function testExtractMergesMultipleBindable(): void
    {
        $q1 = $this->createBindableQuery('SELECT 1', ['__qb0' => 'a', '__qb1' => 'b']);
        $q2 = $this->createBindableQuery('SELECT 2', ['__qb2' => 'c']);

        $result = SqlHelper::extractBindableQueryParams([
            'first' => $q1,
            'second' => $q2,
        ]);

        $this->assertSame(['__qb0' => 'a', '__qb1' => 'b', '__qb2' => 'c'], $result);
    }

    /**
     * @param array<string, mixed> $bind
     */
    private function createBindableQuery(string $sql, array $bind): BindableQuery
    {
        return new class($sql, $bind) implements BindableQuery {
            public function __construct(
                private readonly string $sql,
                private readonly array $bind
            ) {}

            public function __toString(): string
            {
                return $this->sql;
            }

            public function getBindParams(): array
            {
                return $this->bind;
            }
        };
    }
}

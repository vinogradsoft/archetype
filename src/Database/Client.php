<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @phpstan-type DbBindValue mixed
 * @phpstan-type DbBindValues array<int|string, DbBindValue>
 * @phpstan-type DbRow array<string, mixed>
 * @phpstan-type DbRows array<int, DbRow>
 * @phpstan-type DbInsertResult array{lastInsertId:?string,rowCount:int,rows:DbRows}
 * @phpstan-type DbAffectResult array{rowCount:int}
 */
interface Client
{

    /**
     * @param DbBindValues|null $bindValues
     * @return DbRows
     */
    public function select(string $query, ?array $bindValues = null): array;

    /**
     * @param DbBindValues|null $bindValues
     * @return iterable<int, DbRow>
     */
    public function selectStream(string $query, ?array $bindValues = null): iterable;

    /**
     * @param DbBindValues|null $bindValues
     * @return DbInsertResult
     */
    public function insert(string $query, ?array $bindValues = null): array;

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    public function update(string $query, ?array $bindValues = null): array;

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    public function delete(string $query, ?array $bindValues = null): array;

    /**
     * @return TransactionExecutor
     */
    public function getTransactionManager(): TransactionExecutor;

}

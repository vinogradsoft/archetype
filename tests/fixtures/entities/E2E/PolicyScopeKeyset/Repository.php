<?php
declare(strict_types=1);

namespace Archetype\E2E\PolicyScopeKeyset;

use Archetype\Query\BindableQuery;

interface Repository
{
    /** @return Post[] */
    public function findVisiblePosts(PostScope $scope, PostKeyset $page): array;

    /** @return list<array<string, mixed>> */
    public function summary(int $authorId, PostSummary $projection): array;

    /** @return Post[] */
    public function windowed(int $authorId, ?int $candidate, PostKeyset $page): array;

    /** @return Post[] */
    public function findPublished(AuthorKeyset $page): array;

    /** @return Post[] */
    public function findEither(int $authorId, int $first, int $second): array;

    public function renameEither(int $authorId, int $first, int $second, string $title): int;

    public function renameMatching(int $authorId, string $title, BindableQuery $condition): int;

    public function insertColumn(int $authorId, int $actorId, int $id, string $column, string $value): void;

    public function deleteEither(int $authorId, int $first, ?int $second): int;

    /** @return Post[] */
    public function findByTitle(int $authorId, ?string $title): array;

    /** @return Post[] */
    public function findFromQueries(int $authorId, BindableQuery $first, BindableQuery $second): array;

    public function insertPair(int $authorId, int $actorId, int $first, int $second): void;

    /** @param array<int, string> $titles */
    public function insertTitles(int $authorId, int $actorId, array $titles): void;

    /** @param iterable<array{id:int, title:string}|object> $items */
    public function insertBatch(int $authorId, int $actorId, iterable $items): void;
}

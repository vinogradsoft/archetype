<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\E2E\PostCommentsBatch\Post;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eSelectBatchChunkTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users_batch';
    private const string POST_TABLE = 'archetype_e2e_posts_batch';
    private const string COMMENT_TABLE = 'archetype_e2e_comments_batch';

    private static ?string $registryClass = null;

    public function testSelectBatchChunkWithPostgres(): void
    {
        $stats = ['user_selects' => 0];
        $registry = ServerDatabase::registry('pgsql', $this->countUserSelects($stats));

        $this->runScenario($registry, $stats);
    }

    public function testSelectBatchChunkWithMySql(): void
    {
        $stats = ['user_selects' => 0];
        $registry = ServerDatabase::registry('mysql', $this->countUserSelects($stats));

        $this->runScenario($registry, $stats);
    }

    private function runScenario(ClientRegistry $registry, array &$stats): void
    {
        $this->resetTables($registry);

        $client = $registry->get('default');
        $client->update(
            'INSERT INTO ' . self::USER_TABLE . ' (id, username) VALUES ' .
            '(10, \'u10\'), (11, \'u11\'), (12, \'u12\'), (13, \'u13\'), (14, \'u14\')'
        );
        $client->update(
            'INSERT INTO ' . self::POST_TABLE . ' (id, user_id, title) VALUES (1, 1, \'post\')'
        );
        $client->update(
            'INSERT INTO ' . self::COMMENT_TABLE . ' (id, post_id, user_id, body) VALUES ' .
            '(100, 1, 10, \'c1\'), (101, 1, 11, \'c2\'), (102, 1, 12, \'c3\'), (103, 1, 13, \'c4\'), (104, 1, 14, \'c5\')'
        );

        $mapper = $this->createMapper($registry);
        $posts = $mapper->findPostsByUser(1);

        $this->assertCount(1, $posts);
        $post = $posts[0];
        $this->assertInstanceOf(Post::class, $post);
        $this->assertCount(5, $post->comments);
        $usernames = [];
        foreach ($post->comments as $comment) {
            $this->assertNotNull($comment->author);
            $usernames[] = $comment->author->username;
        }
        sort($usernames);
        $this->assertSame(['u10', 'u11', 'u12', 'u13', 'u14'], $usernames);

        $this->assertSame(3, $stats['user_selects']);

        $this->assertSame([], $mapper->findUsersByIds([]));
        $this->assertSame(4, $stats['user_selects']);
        $authors = array_column($post->comments, 'author', 'userId');
        $users = $mapper->findUsersByIds([10, 12, 14]);
        $this->assertSame(5, $stats['user_selects']);
        $this->assertEqualsCanonicalizing([10, 12, 14], array_column($users, 'id'));
        foreach ($users as $user) {
            $this->assertSame($authors[$user->id], $user);
        }
    }

    private function resetTables(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::COMMENT_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::POST_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::USER_TABLE);
        $client->update(
            'CREATE TABLE ' . self::USER_TABLE . ' (id INTEGER PRIMARY KEY, username VARCHAR(255) NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::POST_TABLE . ' (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title VARCHAR(255) NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::COMMENT_TABLE . ' (id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, user_id INTEGER NOT NULL, body VARCHAR(255) NOT NULL)'
        );
    }

    private function createMapper(ClientRegistry $registry): object
    {
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-post-comments-batch.xml')
        );
        return $registryClass::create($registry, new SessionContext());
    }

    private function countUserSelects(array &$stats): callable
    {
        return static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $conn,
            ?float $durationMs
        ) use (&$stats): void {
            if ($kind === 'select' && str_contains($sql, 'FROM ' . self::USER_TABLE)) {
                $stats['user_selects']++;
            }
        };
    }
}

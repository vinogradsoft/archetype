<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\PostCommentsBatch\Post;
use PHPUnit\Framework\TestCase;

final class DbE2eSelectBatchChunkTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users_batch';
    private const string POST_TABLE = 'archetype_e2e_posts_batch';
    private const string COMMENT_TABLE = 'archetype_e2e_comments_batch';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testSelectBatchChunkWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $stats = ['user_selects' => 0];
        $params['logger'] = $this->sqlLogger($stats);

        $registry = new ClientRegistry();
        $registry->registerPdoPg('default', $params);

        $this->runScenario($registry, $stats);
    }

    public function testSelectBatchChunkWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $stats = ['user_selects' => 0];
        $params['logger'] = $this->sqlLogger($stats);

        $registry = new ClientRegistry();
        $registry->registerPdoMy('default', $params);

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
        $this->ensureGenerated();

        $registryClass = self::$registryClass;
        if ($registryClass === null) {
            throw new \RuntimeException('Generated registry class was not resolved.');
        }

        return $registryClass::create($registry);
    }

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-post-comments-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $written = $generator->write($mapping, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapping->mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapping->mapper->getNamespace());
        self::$registryClass = $mapping->mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$generated = true;
    }

    private function pgParams(): ?array
    {
        $host = getenv('ARCHETYPE_TEST_PG_HOST');
        $db = getenv('ARCHETYPE_TEST_PG_DB');
        $user = getenv('ARCHETYPE_TEST_PG_USER');
        if ($host === false || $db === false || $user === false) {
            return null;
        }

        $params = [
            'host' => $host,
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        $port = getenv('ARCHETYPE_TEST_PG_PORT');
        if ($port !== false && $port !== '') {
            $params['port'] = (int)$port;
        }

        $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
        if ($sslmode !== false && $sslmode !== '') {
            $params['sslmode'] = $sslmode;
        }

        return $params;
    }

    private function mysqlParams(): ?array
    {
        $db = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $user = getenv('ARCHETYPE_TEST_MYSQL_USER');
        $host = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $socket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        if ($db === false || $user === false || ($host === false && $socket === false)) {
            return null;
        }

        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        if ($socket !== false && $socket !== '') {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
            if ($port !== false && $port !== '') {
                $params['port'] = (int)$port;
            }
        }

        $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
        if ($charset !== false && $charset !== '') {
            $params['charset'] = $charset;
        }

        return $params;
    }

    private function sqlLogger(array &$stats): callable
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

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

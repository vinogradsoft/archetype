<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleNested\Comment;
use Archetype\Codegen\Post\ExampleNested\ExampleNestedRegistry;
use Archetype\Codegen\Post\ExampleNested\JoinedAnonymousRegistry;
use Archetype\Codegen\Post\ExampleNested\JoinedCompositeRegistry;
use Archetype\Codegen\Post\ExampleNested\JoinedDynamicRegistry;
use Archetype\Codegen\Post\ExampleNested\JoinedLockedRegistry;
use Archetype\Codegen\Post\ExampleNested\Post;
use Archetype\Codegen\Post\ExampleNested\User;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

interface JoinClient extends Client, ProviderCapabilitiesProvider {}

final class CodegenAssociationCollectionIntegrationTest extends TestCase
{
    public function testPessimisticLockRefreshesManagedJoinAndPrefixedChildren(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested.xml'));
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            ['<mapper ', '<select ', 'LEFT JOIN'],
            ['<mapper classPrefix="JoinedLocked" ', '<select lock="update" ', 'JOIN'],
            $xml
        ));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $tx = $this->createStub(TransactionExecutor::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('getScopeId')->willReturn(7);
        $row = ['post_id' => 1, 'post_title' => 'First', 'user_id' => 7, 'user_username' => 'Alice',
            'comment_id' => 4, 'comment_body' => 'Initial'];
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::never())->method('selectStream');
        $client->expects(self::exactly(3))->method('select')->willReturnCallback(
            static function (string $sql) use (&$row): array {
                self::assertStringEndsWith('FOR UPDATE', $sql);
                return [$row, $row];
            }
        );
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = JoinedLockedRegistry::create($clients, new SessionContext());
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $post = $mapper->findPostsByUser(7)[0];
        $author = MapperHelper::readKey($post, 'author');
        $comment = MapperHelper::readKey($post, 'comments')[0];
        $row = ['post_title' => 'Changed', 'user_username' => 'Bob', 'comment_body' => 'Edited'] + $row;
        self::assertSame([$post], $mapper->findPostsByUser(7));
        self::assertSame('Changed', MapperHelper::readKey($post, 'title'));
        self::assertSame($author, MapperHelper::readKey($post, 'author'));
        self::assertSame('Bob', MapperHelper::readKey($author, 'username'));
        self::assertSame([$comment], MapperHelper::readKey($post, 'comments'));
        self::assertSame('Edited', MapperHelper::readKey($comment, 'body'));
        self::assertSame('Edited', $snapshots->get(Comment::class, '4')['body']);
        MapperHelper::assignKey($comment, 'body', 'Local');
        try {
            $mapper->findPostsByUser(7);
            self::fail('A locked join overwrote a dirty collection element.');
        } catch (\LogicException $error) {
            self::assertStringContainsString(Comment::class, $error->getMessage());
        }
        self::assertSame('Local', MapperHelper::readKey($comment, 'body'));
    }

    public function testJoinedObjectsShareIdentityWithoutSharingCollectionMembership(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $first = ['post_id' => 1, 'post_title' => 'First', 'user_id' => 7, 'user_username' => 'Alice',
            'comment_id' => 4, 'comment_body' => 'Initial'];
        $rows = [
            $first, $first,
            ['comment_id' => 2, 'comment_body' => 'Next'] + $first,
            ['comment_id' => null, 'comment_body' => 'No id'] + $first,
            ['post_id' => 2, 'post_title' => 'Second'] + $first,
            ['post_id' => 3, 'post_title' => 'Empty', 'comment_id' => null, 'comment_body' => null] + $first,
        ];
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('select');
        $client->expects(self::exactly(3))->method('selectStream')->willReturnCallback(static function () use (&$rows): iterable {
            yield from $rows;
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = ExampleNestedRegistry::create($clients, new SessionContext());
        $identity = $mapper->sessionContext()->identityMap;
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $posts = $mapper->findPostsByUser(7);
        self::assertCount(3, $posts);
        $comments = MapperHelper::readKey($posts[0], 'comments');
        self::assertSame([4, 2], array_map(static fn(Comment $c) => MapperHelper::readKey($c, 'id'), $comments));
        self::assertSame([], MapperHelper::readKey($posts[2], 'comments'));
        $author = MapperHelper::readKey($posts[0], 'author');
        self::assertSame($author, MapperHelper::readKey($posts[1], 'author'));
        self::assertSame($author, $identity->get(User::class, '7'));
        self::assertSame([$comments[0]], MapperHelper::readKey($posts[1], 'comments'));
        self::assertSame($comments[0], $identity->get(Comment::class, '4'));
        $initial = $snapshots->get(Comment::class, '4');
        self::assertNotNull($initial);

        MapperHelper::assignKey($comments[0], 'body', 'Unsaved');
        $rows = [['comment_body' => 'External'] + $first];
        $again = MapperHelper::readKey($mapper->findPostsByUser(7)[0], 'comments');
        self::assertSame([$comments[0]], $again);
        self::assertSame('Unsaved', MapperHelper::readKey($again[0], 'body'));
        self::assertSame($initial, $snapshots->get(Comment::class, '4'));

        $identity->clear();
        $snapshots->clear();
        $fresh = MapperHelper::readKey($mapper->findPostsByUser(7)[0], 'comments');
        self::assertNotSame($comments[0], $fresh[0]);
        self::assertSame('External', MapperHelper::readKey($fresh[0], 'body'));
    }

    public function testNestedJoinUsesCompleteKeyAndReusesAnAlreadyManagedObject(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Archetype\Codegen\Post\ExampleNested" classPrefix="JoinedComposite"
        interface="Archetype\Codegen\Post\ExampleNested\PostRepository">
  <resultMap id="User" type="Archetype\Codegen\Post\ExampleNested\User">
    <id property="tenantId" column="tenant_id"/>
    <id property="id" column="id"/>
    <result property="username" column="username"/>
  </resultMap>
  <resultMap id="Comment" type="Archetype\Codegen\Post\ExampleNested\Comment">
    <id property="id" column="id"/>
    <association property="author" resultMap="User" columnPrefix="user_"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNested\Post">
    <id property="id" column="id"/>
    <collection property="comments" resultMap="Comment" columnPrefix="comment_"/>
  </resultMap>
  <select id="findPostsByUser" resultMap="Post">
    SELECT p.id, c.id AS comment_id, c.user_id AS comment_user_id,
           c.tenant_id AS comment_user_tenant_id, u.username AS comment_user_username
    FROM posts p JOIN comments c ON c.post_id = p.id
    JOIN users u ON u.id = c.user_id AND u.tenant_id = c.tenant_id
    WHERE p.user_id = #{userId} ORDER BY p.id, c.id
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $base = ['id' => 1, 'comment_user_id' => 7, 'comment_user_username' => 'Database'];
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn([
            ['comment_id' => 1, 'comment_user_tenant_id' => 10] + $base,
            ['comment_id' => 2, 'comment_user_tenant_id' => 20] + $base,
            ['comment_id' => 3, 'comment_user_tenant_id' => 10] + $base,
            ['comment_id' => 4, 'comment_user_tenant_id' => null] + $base,
        ]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = JoinedCompositeRegistry::create($clients, new SessionContext());
        $identity = $mapper->sessionContext()->identityMap;
        $author = new User();
        MapperHelper::assignKey($author, 'tenantId', 10);
        MapperHelper::assignKey($author, 'id', 7);
        MapperHelper::assignKey($author, 'username', 'Local');
        $identity->put(User::class, IdentityKey::encode([7, 10]), $author);
        $comments = MapperHelper::readKey($mapper->findPostsByUser(7)[0], 'comments');
        self::assertSame($author, MapperHelper::readKey($comments[0], 'author'));
        self::assertSame($author, MapperHelper::readKey($comments[2], 'author'));
        self::assertSame('Local', MapperHelper::readKey($author, 'username'));
        $other = MapperHelper::readKey($comments[1], 'author');
        self::assertNotSame($author, $other);
        self::assertSame(20, MapperHelper::readKey($other, 'tenantId'));
        self::assertNull(MapperHelper::readKey($comments[3], 'author'));
        self::assertSame($other, $identity->get(User::class, IdentityKey::encode([7, 20])));
    }

    public function testFailedCursorDoesNotPublishAPartialGraphOrDiscardManagedState(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('select');
        $client->expects(self::once())->method('selectStream')->willReturnCallback(static function (): iterable {
            yield ['post_id' => 1, 'post_title' => 'First', 'user_id' => 7, 'user_username' => 'DB',
                'comment_id' => 4, 'comment_body' => 'Incomplete'];
            throw new \RuntimeException('Fetch interrupted');
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = ExampleNestedRegistry::create($clients, new SessionContext());
        $identity = $mapper->sessionContext()->identityMap;
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $identity->put(User::class, '7', $author = new User());
        $snapshots->put(User::class, '7', ['username' => 'Local']);
        try {
            $mapper->findPostsByUser(7);
            self::fail('The cursor error must propagate');
        } catch (\RuntimeException $error) {
            self::assertSame('Fetch interrupted', $error->getMessage());
        }
        self::assertSame([$author], array_values($identity->getAll()));
        self::assertSame(['username' => 'Local'], $snapshots->get(User::class, '7'));
        self::assertNull($snapshots->get(Post::class, '1'));
        self::assertNull($snapshots->get(Comment::class, '4'));
    }

    public function testDynamicJoinRespectsProviderAndSharesNewObjectsAcrossPaths(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Archetype\Codegen\Post\ExampleNested" classPrefix="JoinedDynamic"
        interface="Archetype\Codegen\Post\ExampleNested\PostRepository">
  <resultMap id="User" type="Archetype\Codegen\Post\ExampleNested\User">
    <id property="id" column="id"/>
    <result property="username" column="username"/>
  </resultMap>
  <resultMap id="Comment" type="Archetype\Codegen\Post\ExampleNested\Comment">
    <id property="id" column="id"/>
    <association property="author" resultMap="User" columnPrefix="user_"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNested\Post">
    <id property="id" column="id"/>
    <association property="author" resultMap="User" columnPrefix="user_"/>
    <collection property="comments" resultMap="Comment" columnPrefix="comment_"/>
  </resultMap>
  <select id="findPostsByUser" resultMap="Post">
    SELECT p.id, p.user_id, c.id AS comment_id, c.user_id AS comment_user_id
    FROM posts p JOIN comments c ON c.post_id = p.id
    <where><if test="userId != null">p.user_id = #{userId}</if></where>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        foreach ([true, false] as $stream) {
            $client = $this->createMock(JoinClient::class);
            $client->method('providerCapabilities')->willReturn(new ProviderCapabilities(true, true, true, true, $stream, true, true));
            $client->expects(self::never())->method($stream ? 'select' : 'selectStream');
            $client->expects(self::once())->method($stream ? 'selectStream' : 'select')
                ->with(self::stringContains('p.user_id ='), self::callback(static fn(array $bind) => array_values($bind) === [7]))
                ->willReturn([['id' => 2, 'user_id' => 7, 'user_username' => 'First', 'comment_id' => 4,
                    'comment_user_id' => 7, 'comment_user_username' => 'Second']]);
            $clients = new ClientRegistry();
            $clients->register('default', static fn() => $client);
            $mapper = JoinedDynamicRegistry::create($clients, new SessionContext());
            $identity = $mapper->sessionContext()->identityMap;
            $post = $mapper->findPostsByUser(7)[0];
            $comment = MapperHelper::readKey($post, 'comments')[0];
            $author = MapperHelper::readKey($post, 'author');
            self::assertSame('First', MapperHelper::readKey($author, 'username'));
            self::assertSame($author, MapperHelper::readKey($comment, 'author'));
            self::assertSame($author, $identity->get(User::class, '7'));
        }
    }

    public function testKeylessAssociationStillRequiresAValueAndBelongsToItsParent(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Archetype\Codegen\Post\ExampleNested" classPrefix="JoinedAnonymous"
        interface="Archetype\Codegen\Post\ExampleNested\PostRepository">
  <resultMap id="User" type="Archetype\Codegen\Post\ExampleNested\User">
    <result property="username" column="username"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNested\Post">
    <id property="id" column="post_id"/>
    <association property="author" resultMap="User" columnPrefix="user_"/>
  </resultMap>
  <select id="findPostsByUser" resultMap="Post">
    SELECT p.id AS post_id, u.username AS user_username
    FROM posts p LEFT JOIN users u ON u.id = p.user_id WHERE p.user_id = #{userId}
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $row = ['user_username' => 'Same'];
        $client = $this->createStub(Client::class);
        $client->method('selectStream')->willReturn([
            ['post_id' => 1] + $row,
            ['post_id' => 2] + $row,
            ['post_id' => 3, 'user_username' => null] + $row,
        ]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $posts = JoinedAnonymousRegistry::create($clients, new SessionContext())->findPostsByUser(7);
        $first = MapperHelper::readKey($posts[0], 'author');
        $second = MapperHelper::readKey($posts[1], 'author');
        self::assertInstanceOf(User::class, $first);
        self::assertInstanceOf(User::class, $second);
        self::assertNotSame($first, $second);
        self::assertNull(MapperHelper::readKey($posts[2], 'author'));
    }

    public function testCacheAndNestedSelectsKeepBufferedAccess(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested');
        $xml = file_get_contents($path . '.xml');
        $cached = str_replace('id="findPostsByUser"', 'id="findPostsByUser" cacheTtl="30"', $xml);
        $secondary = $compiler->compileXml(<<<'XML'
<mapper namespace="Archetype\Codegen\Post\ExampleNested"
        interface="Archetype\Codegen\Post\ExampleNested\PostCollectionRepository">
  <resultMap id="User" type="Archetype\Codegen\Post\ExampleNested\User">
    <id property="id" column="id"/>
  </resultMap>
  <resultMap id="Comment" type="Archetype\Codegen\Post\ExampleNested\Comment">
    <id property="id" column="id"/>
    <association property="author" resultMap="User" columnPrefix="user_"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNested\Post">
    <id property="id" column="id"/>
    <collection property="comments" select="findCommentsByPost" column="id"/>
  </resultMap>
  <select id="findPostsByUser" resultMap="Post">SELECT id FROM posts WHERE user_id = #{userId}</select>
  <select id="findCommentsByPost" resultMap="Comment">SELECT id, user_id FROM comments WHERE post_id = #{postId}</select>
</mapper>
XML);
        foreach ([
            $compiler->compileXml($cached),
            $compiler->compileFile($path . '-select.xml'),
            $compiler->compileFile($path . '-select-batch.xml'),
            $secondary,
        ] as $mapping) {
            $files = $generator->generate($mapping)->all();
            $code = $files['Archetype/Codegen/Post/ExampleNested/ExampleNestedDataAccess.php'];
            $access = new GeneratedClassSource($code, $mapping->symbols->dataAccess);
            self::assertStringStartsWith(
                'public function findPostsByUser(int $userId): array',
                $access->publicMethod('findPostsByUser')
            );
            self::assertStringNotContainsString('selectStream(', $code);
        }
    }

    public function testAssociationAndCollectionGenerateGroupingCode(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];
        $mapper = new GeneratedClassSource($mapperCode, $mapping->symbols->mapper);
        $posts = $mapper->publicMethod('findPostsByUser');

        $this->assertStringNotContainsString('buildKey', $mapperCode);
        self::assertStringContainsString("IdentityKey::column(\$row['post_id'] ??", $posts);
        $this->assertStringNotContainsString('rowHasAnyValue', $mapperCode);
        self::assertStringContainsString('collectionBuckets', $posts);
        self::assertStringContainsString("assignKey(\$root, 'comments'", $posts);

        $constructorPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);
        $constructor = new GeneratedClassSource($files[$constructorPath], $mapping->symbols->objectConstructor);
        $build = $constructor->publicMethod('buildForPost');
        self::assertStringStartsWith('public function buildForPost(array $row, string $prefix = \'\')', $build);
        self::assertStringContainsString('($this->hydratorPost())($obj, $row, $prefix);', $build);
        self::assertStringContainsString("\$key = \$prefix . 'post_id';", $constructor->privateMethod('hydratorPost'));
    }
}

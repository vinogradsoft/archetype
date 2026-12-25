<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlFile;
use Archetype\XmlMerge\XmlMergeException;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;

/** @group security */
final class XmlMergeServiceTest extends TestCase
{
    private ?string $tmpDir = null;

    protected function tearDown(): void
    {
        if ($this->tmpDir !== null && is_dir($this->tmpDir)) {
            $this->deleteDir($this->tmpDir);
        }
        $this->tmpDir = null;
    }

    public function testMergeKeepsSchemaHintAndNamespacedAttributesDistinct(): void
    {
        $base = $this->writeXml('base.xml', <<<'XML'
<mapper namespace="App.Weather" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="weather.xsd" xmlns:meta="urn:metadata" meta:namespace="extra">
  <select id="temperature" resultType="array">SELECT 15 AS degrees_c</select>
</mapper>
XML);
        $result = (new XmlMergeService())->mergeFiles([$base]);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($result->mergedXml['App.Weather']));
        $root = $document->documentElement;
        self::assertSame('App.Weather', $root->getAttribute('namespace'));
        self::assertSame('extra', $root->getAttributeNS('urn:metadata', 'namespace'));
        self::assertSame('weather.xsd', $root->getAttributeNS(
            'http://www.w3.org/2001/XMLSchema-instance',
            'noNamespaceSchemaLocation'
        ));
        self::assertFalse($root->hasAttribute('noNamespaceSchemaLocation'));
    }

    public function testMergeReplacesStatementWithSameTypeAndId(): void
    {
        $base = $this->writeXml(
            'base.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.User.Repository">
  <select id="findUser">SELECT 1</select>
</mapper>
XML
        );
        $override = $this->writeXml(
            'override.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.User.Repository">
  <select id="findUser">SELECT 2</select>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$base, $override]);

        self::assertFalse($result->hasConflicts());
        self::assertArrayHasKey('App.User.Repository', $result->mergedXml);
        self::assertSame([$base => 'App.User.Repository', $override => 'App.User.Repository'], $result->mapperKeyByFile);
        self::assertStringContainsString('SELECT 2', $result->mergedXml['App.User.Repository']);
        self::assertStringNotContainsString('SELECT 1', $result->mergedXml['App.User.Repository']);
        self::assertSame(
            $override,
            $result->sourceOf('App.User.Repository', 'statement', 'findUser')
        );
    }

    public function testARepeatedFileIsAppliedOnceAtItsLastPosition(): void
    {
        $a = $this->writeXml('a.xml', '<mapper namespace="App"><sql id="scope">a</sql><criteria id="all"/></mapper>');
        $b = $this->writeXml('b.xml', '<mapper namespace="App"><sql id="scope">b</sql></mapper>');
        $result = (new XmlMergeService())->mergeFiles([$a, $b, $a]);

        self::assertSame([$b, $a], array_keys($result->mapperKeyByFile));
        self::assertSame($a, $result->sourceOf('App', 'sql', 'scope'));
        self::assertSame(1, substr_count($result->mergedXml['App'], '<criteria '));
    }

    public function testOnlyReplaceableDeclarationsDiscardEarlierOrigins(): void
    {
        $files = [];
        foreach (['one', 'two', 'three'] as $name) {
            $files[] = $this->writeXml($name . '.xml', <<<XML
                <mapper namespace="App">
                  <sql id="columns">{$name}</sql>
                  <resultMap id="Map" type="Station"/>
                  <select id="read" profile="pg">SELECT {$name}</select>
                  <pagination id="Page"/>
                </mapper>
                XML);
        }
        $merge = (new XmlMergeService())->mergeFiles($files);
        foreach ([['sql', 'columns', null], ['resultMap', 'Map', null], ['statement', 'read', 'pg']] as [$kind, $id, $profile]) {
            self::assertSame($files[2], $merge->sourceOf('App', $kind, $id, $profile));
            self::assertNull($merge->origin('App', $kind, $id, $profile, occurrence: 2));
        }
        foreach ($files as $i => $file) {
            $origin = $merge->origin('App', 'pagination', 'Page', occurrence: $i + 1);
            self::assertSame($file, $origin->sourceFile);
            self::assertSame(5, $origin->line);
        }
        self::assertNull($merge->origin('App', 'pagination', 'Page', occurrence: 4));
    }

    public function testMergeCollectsConflictWhenStatementTypeDiffers(): void
    {
        $base = $this->writeXml(
            'base.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Sync.Repository">
  <select id="syncRow">SELECT 1</select>
</mapper>
XML
        );
        $override = $this->writeXml(
            'override.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Sync.Repository">
  <update id="syncRow">UPDATE t SET a = 1</update>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$base, $override], failOnConflict: false);

        self::assertTrue($result->hasConflicts());
        self::assertCount(1, $result->conflicts);
        $conflict = $result->conflicts[0];
        self::assertSame('type_mismatch', $conflict->type);
        self::assertSame('statement', $conflict->entityKind);
        self::assertSame('syncRow', $conflict->entityId);
        self::assertSame($base, $conflict->currentFile);
        self::assertSame($override, $conflict->incomingFile);
        self::assertSame('App.Sync.Repository|statement|syncRow', $conflict->mergeKey());
        self::assertStringContainsString('current=' . $base, $conflict->message);
        self::assertStringContainsString('incoming=' . $override, $conflict->message);
        self::assertSame('App.Sync.Repository|statement|syncRow', $conflict->toArray()['mergeKey']);
        self::assertStringContainsString('SELECT 1', $result->mergedXml['App.Sync.Repository']);
        self::assertStringNotContainsString('UPDATE t SET a = 1', $result->mergedXml['App.Sync.Repository']);
    }

    public function testStatementTypeCannotChangeBetweenProfiles(): void
    {
        $base = $this->writeXml('base.xml', <<<'XML'
<mapper namespace="App\Weather">
  <select id="read">SELECT 1</select>
  <select id="read" profile="pg">SELECT 2</select>
</mapper>
XML);
        $override = $this->writeXml('override.xml', <<<'XML'
<mapper namespace="App\Weather">
  <update id="read" profile="mysql">UPDATE stations SET temperature = 0</update>
</mapper>
XML);
        $result = (new XmlMergeService())->mergeFiles([$base, $override], failOnConflict: false);
        self::assertCount(1, $result->conflicts);
        self::assertSame('App\Weather|statement|read|mysql', $result->conflicts[0]->mergeKey());
        self::assertSame($base, $result->sourceOf('App\Weather', 'statement', 'read'));
        self::assertSame($base, $result->sourceOf('App\Weather', 'statement', 'read', 'pg'));
        self::assertNull($result->sourceOf('App\Weather', 'statement', 'read', 'mysql'));
        self::assertStringNotContainsString('UPDATE', $result->mergedXml['App\Weather']);
    }

    public function testProfileReplacementsKeepTheirPositionAndTheWinningSourcesForConflicts(): void
    {
        $base = $this->writeXml('base.xml', <<<'XML'
            <mapper namespace="App">
              <select id="read" profile="pg">SELECT 1</select>
              <select id="read">SELECT 2</select>
              <select id="read" profile="sqlite">SELECT 3</select>
            </mapper>
            XML);
        $overrides = $this->writeXml('overrides.xml', <<<'XML'
            <mapper namespace="App">
              <select id="read" profile="mysql">SELECT 4</select>
              <select id="read" profile="pg">SELECT 5</select>
            </mapper>
            XML);
        $conflicts = $this->writeXml('conflicts.xml', <<<'XML'
            <mapper namespace="App">
              <insert id="read" profile="sqlite">INSERT INTO t VALUES (6)</insert>
              <update id="read" profile="extra">UPDATE t SET x = 7</update>
              <select id="read" profile="mysql">SELECT 8</select>
            </mapper>
            XML);
        $result = (new XmlMergeService())->mergeFiles([$base, $overrides, $conflicts], failOnConflict: false);
        self::assertSame([$base, $overrides], array_column($result->conflicts, 'currentFile'));
        self::assertSame(['sqlite', 'extra'], array_column($result->conflicts, 'profile'));
        self::assertSame($base, $result->sourceOf('App', 'statement', 'read'));
        self::assertNull($result->sourceOf('App', 'statement', 'read', 'extra'));
        self::assertSame($overrides, $result->sourceOf('App', 'statement', 'read', 'pg'));
        self::assertSame(3, $result->origin('App', 'statement', 'read', 'pg')->line);
        self::assertSame($conflicts, $result->sourceOf('App', 'statement', 'read', 'mysql'));
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($result->mergedXml['App']));
        self::assertSame('SELECT 5SELECT 2SELECT 3SELECT 8', $doc->documentElement->textContent);
    }

    public function testPreValidationNamesCannotOverwriteAnotherMapperOrAProfileThroughReportSeparators(): void
    {
        $base = $this->writeXml('base.xml', <<<'XML'
            <mapper namespace="App">
              <sql id="one|sql|two">a</sql>
              <select id="read" profile="pg">SELECT 1</select>
              <select id="read">SELECT 2</select>
            </mapper>
            XML);
        $other = $this->writeXml('other.xml', '<mapper interface="App|sql|one"><sql id="two">b</sql></mapper>');
        $invalid = $this->writeXml('invalid.xml', <<<'XML'
            <mapper namespace="App">
              <select id="read|pg">SELECT 3</select>
              <select id="read" profile="">SELECT 4</select>
            </mapper>
            XML);
        $result = (new XmlMergeService())->mergeFiles([$base, $other, $invalid]);
        self::assertSame($base, $result->sourceOf('App', 'sql', 'one|sql|two'));
        self::assertSame($other, $result->sourceOf('App|sql|one', 'sql', 'two'));
        self::assertSame($base, $result->sourceOf('App', 'statement', 'read', 'pg'));
        self::assertSame($invalid, $result->sourceOf('App', 'statement', 'read|pg'));
        self::assertSame($base, $result->sourceOf('App', 'statement', 'read'));
        self::assertSame($invalid, $result->sourceOf('App', 'statement', 'read', ''));
        self::assertSame(4, substr_count($result->mergedXml['App'], '<select '));
    }

    public function testMapperKeyUsesTheSameNamespaceAsTheParser(): void
    {
        $base = $this->writeXml('base.xml', <<<'XML'
<mapper namespace="App\Weather">
  <sql id="scope">temperature &gt; 0</sql>
</mapper>
XML);
        $override = $this->writeXml('override.xml', <<<'XML'
<mapper namespace="  \App\Weather\  ">
  <select id="warm" resultType="array">SELECT id FROM stations WHERE <include refid="scope"/></select>
</mapper>
XML);
        $result = (new XmlMergeService())->mergeFiles([$base, $override]);
        self::assertSame(['App\Weather'], array_keys($result->mergedXml));
        self::assertSame($base, $result->sourceOf('App\Weather', 'sql', 'scope'));
        self::assertSame($override, $result->sourceOf('App\Weather', 'statement', 'warm'));
    }

    public function testAnIncompleteRootCanStillBeGroupedByInterfaceOrFile(): void
    {
        $base = $this->writeXml('base.xml', '<mapper interface="App\Reports"/>');
        $override = $this->writeXml('override.xml', '<mapper namespace=" \ " interface=" App\Reports "/>');
        $anonymous = $this->writeXml('anonymous.xml', '<mapper/>');
        $result = (new XmlMergeService())->mergeFiles([$base, $override, $anonymous]);
        self::assertSame([
            $base => 'App\Reports', $override => 'App\Reports', $anonymous => $anonymous,
        ], $result->mapperKeyByFile);
        self::assertCount(2, $result->mergedXml);
    }

    public function testMergeBuildsOutputForMultipleMappers(): void
    {
        $a = $this->writeXml(
            'a.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.A.Repository">
  <select id="a">SELECT 'a'</select>
</mapper>
XML
        );
        $b = $this->writeXml(
            'b.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.B.Repository">
  <select id="b">SELECT 'b'</select>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$a, $b]);

        self::assertCount(2, $result->mergedXml);
        self::assertArrayHasKey('App.A.Repository', $result->mergedXml);
        self::assertArrayHasKey('App.B.Repository', $result->mergedXml);
    }

    public function testMergeAddsNewStatementFromOverride(): void
    {
        $base = $this->writeXml(
            'add-base.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Add.Repository">
  <select id="findUser">SELECT 1</select>
</mapper>
XML
        );
        $override = $this->writeXml(
            'add-override.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Add.Repository">
  <delete id="deleteUser">DELETE FROM users WHERE id = #{id}</delete>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$base, $override]);

        self::assertFalse($result->hasConflicts());
        $xml = $result->mergedXml['App.Add.Repository'] ?? '';
        self::assertStringContainsString('select id="findUser"', $xml);
        self::assertStringContainsString('delete id="deleteUser"', $xml);
        self::assertSame($base, $result->sourceOf('App.Add.Repository', 'statement', 'findUser'));
        self::assertSame($override, $result->sourceOf('App.Add.Repository', 'statement', 'deleteUser'));
    }

    public function testMergeWithinSingleFileUsesLastWinsForSameTypeDuplicate(): void
    {
        $file = $this->writeXml(
            'dup-same-type.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Duplicate.Repository">
  <select id="findUser">SELECT 1</select>
  <select id="findUser">SELECT 2</select>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$file]);

        self::assertFalse($result->hasConflicts());
        self::assertStringContainsString('SELECT 2', $result->mergedXml['App.Duplicate.Repository']);
        self::assertStringNotContainsString('SELECT 1', $result->mergedXml['App.Duplicate.Repository']);
        self::assertSame(
            $file,
            $result->sourceOf('App.Duplicate.Repository', 'statement', 'findUser')
        );
    }

    public function testMergeWithinSingleFileDetectsTypeConflict(): void
    {
        $file = $this->writeXml(
            'dup-type-conflict.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.DuplicateConflict.Repository">
  <select id="syncRow">SELECT 1</select>
  <update id="syncRow">UPDATE t SET a = 1</update>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$file], failOnConflict: false);

        self::assertTrue($result->hasConflicts());
        self::assertCount(1, $result->conflicts);
        self::assertSame('type_mismatch', $result->conflicts[0]->type);
        self::assertSame('SELECT 1', $this->extractSqlText($result->mergedXml['App.DuplicateConflict.Repository']));
        self::assertStringNotContainsString('UPDATE t SET a = 1', $result->mergedXml['App.DuplicateConflict.Repository']);
    }

    public function testMergeFailsOnTypeConflictByDefault(): void
    {
        $base = $this->writeXml(
            'strict-base.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Strict.Repository">
  <select id="syncRow">SELECT 1</select>
</mapper>
XML
        );
        $override = $this->writeXml(
            'strict-override.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Strict.Repository">
  <update id="syncRow">UPDATE t SET a = 1</update>
</mapper>
XML
        );

        $service = new XmlMergeService();

        try {
            $service->mergeFiles([$base, $override]);
            $this->fail('Expected XmlMergeException was not thrown');
        } catch (XmlMergeException $e) {
            self::assertStringContainsString('Type conflict for statement:syncRow', $e->getMessage());
            self::assertStringContainsString($base, $e->getMessage());
            self::assertStringContainsString($override, $e->getMessage());
            self::assertStringContainsString('App.Strict.Repository|statement|syncRow', $e->getMessage());
            self::assertCount(1, $e->conflicts);
            self::assertSame('type_mismatch', $e->conflicts[0]->type);
        }
    }

    public function testMergeIsDeterministicForSameInput(): void
    {
        $a = $this->writeXml(
            'det-a.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Det.Repository">
  <sql id="cols">id, email</sql>
  <select id="listUsers">SELECT <include refid="cols"/> FROM users</select>
</mapper>
XML
        );
        $b = $this->writeXml(
            'det-b.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Det.Repository">
  <sql id="cols">id, email, status</sql>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $first = $service->mergeFiles([$a, $b]);
        $second = $service->mergeFiles([$a, $b]);

        self::assertSame($first->mergedXml, $second->mergedXml);
        self::assertEquals(iterator_to_array($first->origins()), iterator_to_array($second->origins()));
        self::assertSame(count($first->conflicts), count($second->conflicts));
    }

    public function testReportOrderIncludesSeparatorsWhenOneNameIsAPrefixOfAnother(): void
    {
        $base = $this->writeXml('a.xml', <<<'XML'
            <mapper namespace="App">
              <select id="read" profile="pg">SELECT 1</select>
              <select id="readOne">SELECT 2</select>
              <select id="read">SELECT 3</select>
            </mapper>
            XML);
        $child = $this->writeXml('b.xml', '<mapper namespace="App\Sub"><sql id="filter">x</sql></mapper>');
        $result = (new XmlMergeService())->mergeFiles([$base, $child]);
        self::assertSame(['App', 'App\Sub'], array_keys($result->mergedXml));
        self::assertSame([
            ['App\Sub', 'mapper', null, null],
            ['App\Sub', 'sql', 'filter', null],
            ['App', 'mapper', null, null],
            ['App', 'statement', 'read', null],
            ['App', 'statement', 'readOne', null],
            ['App', 'statement', 'read', 'pg'],
        ], array_map(
            static fn($origin) => [$origin->mapperKey, $origin->kind, $origin->id, $origin->profile],
            iterator_to_array($result->origins()),
        ));
    }

    public function testOriginMapCoversMapperStatementResultMapAndSql(): void
    {
        $base = $this->writeXml(
            'origin-base.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Origin.Repository" interface="App.Origin.Repository">
  <sql id="baseCols">id, email</sql>
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
  </resultMap>
  <select id="findUser" resultMap="UserMap">SELECT id, email FROM users WHERE id = #{id}</select>
</mapper>
XML
        );
        $override = $this->writeXml(
            'origin-override.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Origin.Repository" interface="App.Origin.OverrideRepository">
  <sql id="baseCols">id, email, status</sql>
  <resultMap id="UserMap" type="App\Entity\User">
    <id property="id" column="id"/>
    <result property="status" column="status"/>
  </resultMap>
</mapper>
XML
        );

        $service = new XmlMergeService();
        $result = $service->mergeFiles([$base, $override]);

        self::assertSame($override, $result->sourceOf('App.Origin.Repository'));
        self::assertSame($base, $result->sourceOf('App.Origin.Repository', 'statement', 'findUser'));
        self::assertSame($override, $result->sourceOf('App.Origin.Repository', 'resultMap', 'UserMap'));
        self::assertSame($override, $result->sourceOf('App.Origin.Repository', 'sql', 'baseCols'));

        $entryKinds = array_map(
            static fn($entry): string => $entry->kind . ':' . ($entry->id ?? ''),
            iterator_to_array($result->origins())
        );
        self::assertContains('mapper:', $entryKinds);
        self::assertContains('statement:findUser', $entryKinds);
        self::assertContains('resultMap:UserMap', $entryKinds);
        self::assertContains('sql:baseCols', $entryKinds);
    }

    public function testRevalidationRejectsSymlinkSwapAfterValidation(): void
    {
        $inside = $this->writeXml(
            'swap-inside.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Swap.Repository">
  <select id="a">SELECT 1</select>
</mapper>
XML
        );
        $outside = $this->writeXml(
            'swap-outside.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.Swap.Repository">
  <select id="a">SELECT 999</select>
</mapper>
XML
        );

        $real = realpath($inside);
        self::assertIsString($real);
        $signature = MapperXmlFile::capture($real, MapperXmlDocument::maxBytes());

        @unlink($inside);
        symlink($outside, $inside);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('changed after validation');
        $signature->read();
    }

    public function testRevalidationRejectsRegularFileSwapAfterValidation(): void
    {
        $file = $this->writeXml(
            'swap-regular.xml',
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.RegularSwap.Repository">
  <select id="a">SELECT 1</select>
</mapper>
XML
        );

        $real = realpath($file);
        self::assertIsString($real);
        $signature = MapperXmlFile::capture($real, MapperXmlDocument::maxBytes());

        @unlink($file);
        file_put_contents(
            $file,
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App.RegularSwap.Repository">
  <select id="a">SELECT 2</select>
</mapper>
XML
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('changed after validation');
        $signature->read();
    }

    private function writeXml(string $name, string $contents): string
    {
        if ($this->tmpDir === null) {
            $this->tmpDir = sys_get_temp_dir() . '/archetype-xml-merge-' . bin2hex(random_bytes(6));
            mkdir($this->tmpDir, 0775, true);
        }

        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $contents);
        return $path;
    }

    private function deleteDir(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }

    private function extractSqlText(string $xml): string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->loadXML($xml);
        $nodes = $doc->getElementsByTagName('select');
        $first = $nodes->item(0);
        if (!$first instanceof \DOMElement) {
            return '';
        }
        return trim($first->textContent);
    }
}

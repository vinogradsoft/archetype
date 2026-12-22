<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

final class MappedReadRow
{
    public int $id;
    public ?string $label;
    public int $count = 0;
    public bool $active = false;
    public string $forced = 'raw';
    private string $privateValue = 'private';
    protected string $protectedValue = 'protected';
    public string $computed = 'raw';
    public string $virtual {
        get => 'hook';
    }

    public function getLabel(): string
    {
        throw new \LogicException('Snapshot reads must not infer a getter');
    }

    public function display(): string
    {
        return 'getter';
    }
}

final class MappedReadComposite
{
    public int $bucket = 0;
    public int $id = 1;
}

final readonly class MappedReadPoint
{
    public function __construct(public int $x, public int $y) {}
}

final class MappedReadLocation
{
    public int $id = 1;
    public ?MappedReadPoint $point = null;
}

interface MappedReadRepository
{
    public function move(MappedReadLocation $location, array $fields): void;
}

final class MappedReadMagic
{
    public int $id = 1;

    public function __isset(string $key): bool
    {
        return $key === 'label';
    }

    public function __get(string $key): string
    {
        return 'virtual-' . $key;
    }
}

final class CodegenMappedReadTest extends TestCase
{
    public function testSnapshotAndIdentityShareTheDeclaredReadContract(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\Generated\ReadPlan" classPrefix="ReadPlan"
                    interface="Test\Integration\MappedReadRepository">
              <embeddableMap id="Point" type="Test\Integration\MappedReadPoint" constructor="auto" readAccess="reflection">
                <result property="x" column="x" readAccess="mixed"/>
                <result property="y" column="y"/>
              </embeddableMap>
              <resultMap id="Location" type="Test\Integration\MappedReadLocation" update="move">
                <id property="id" column="id"/>
                <embeddable property="point" map="Point" columnPrefix="pos_"/>
              </resultMap>
              <writeMap id="Position" type="Test\Integration\MappedReadLocation">
                <field property="id" column="id" write="insert"/>
                <embeddable property="point" map="Point" columnPrefix="pos_"/>
              </writeMap>
              <resultMap id="Row" type="Test\Integration\MappedReadRow">
                <id property="id" column="id"/>
                <result property="label" column="label"/>
                <result property="count" column="quantity" readAccess="mixed"/>
                <result property="active" column="active"/>
                <result property="forced" column="forced" readAccess="reflection"/>
                <result property="privateValue" column="private_value"/>
                <result property="protectedValue" column="protected_value"/>
                <result property="computed" column="computed" readAccess="getter" getter="display"/>
                <result property="virtual" column="virtual"/>
              </resultMap>
              <resultMap id="Pair" type="Test\Integration\MappedReadComposite">
                <id property="bucket" column="bucket"/>
                <id property="id" column="id"/>
              </resultMap>
              <resultMap id="Magic" type="Test\Integration\MappedReadMagic">
                <id property="id" column="id"/>
                <result property="label" column="label"/>
              </resultMap>
              <update id="move" writeMap="Position">
                UPDATE locations
                <set>
                  <if test="fields.pos_x">pos_x = #{pos_x},</if>
                  <if test="fields.pos_y">pos_y = #{pos_y},</if>
                </set>
                WHERE id = #{id}
              </update>
            </mapper>
            XML);
        $generator = new StubGenerator();
        $generated = $generator->generate($mapping);
        $files = $generated->all();
        $code = $files['Test/Integration/Generated/ReadPlan/ReadPlanMapper.php'];
        self::assertStringContainsString('($entity->id ?? null)', $code);
        self::assertStringContainsString('($entity->label ?? null)', $code);
        self::assertStringContainsString('($entity->count ?? null)', $code);
        self::assertStringContainsString('$entity->display()', $code);
        self::assertStringContainsString('->x ?? null)', $code);
        self::assertStringNotContainsString('->y ?? null)', $code);
        foreach (['privateValue', 'protectedValue', 'forced', 'virtual'] as $field) {
            self::assertStringContainsString("MapperHelper::readKey(\$entity, '$field')", $code);
        }
        GeneratedClasses::load($generated);
        $mapper = Generated\ReadPlan\ReadPlanRegistry::create(new ClientRegistry(), new SessionContext());
        $row = new MappedReadRow();
        self::assertNull($mapper->extractId($row));
        self::assertSame([
            'id' => null,
            'label' => null,
            'count' => 0,
            'active' => false,
            'forced' => 'raw',
            'privateValue' => 'private',
            'protectedValue' => 'protected',
            'computed' => 'getter',
            'virtual' => 'hook',
        ], $mapper->snapshotEntity($row));
        $row->id = 27;
        $row->label = 'L';
        self::assertSame(27, $mapper->extractId($row));
        self::assertSame('L', $mapper->snapshotEntity($row)['label']);
        $row->label = null;
        self::assertNull($mapper->snapshotEntity($row)['label']);

        $pair = new MappedReadComposite();
        self::assertNull($mapper->extractId($pair));
        $pair->bucket = 4;
        self::assertSame([4, 1], $mapper->extractId($pair));
        $mapper->attach($pair);
        self::assertSame($pair, $mapper->merge(clone $pair));
        $magic = new MappedReadMagic();
        self::assertSame(['id' => 1, 'label' => 'virtual-label'], $mapper->snapshotEntity($magic));
        $location = new MappedReadLocation();
        self::assertSame(['pos_x' => null, 'pos_y' => null], $mapper->snapshotEntity($location));
        $location->point = new MappedReadPoint(0, 42);
        self::assertSame(['pos_x' => 0, 'pos_y' => 42], $mapper->snapshotEntity($location));
    }
}

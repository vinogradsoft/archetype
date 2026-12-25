<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

/** @group security */
final class CodegenPostgresCompositionTest extends TestCase
{
    public static function suffixes(): iterable
    {
        $pair = ['sign' => '$', 'digits' => '10'];
        $loop = '<foreach collection="parts">${item}</foreach>';
        foreach (['Pg' => SqlDialect::PgSql, 'Unknown' => null] as $name => $target) {
            yield $name . 'If' => [$target, '<if test="active">${sign}${digits}</if>', ['active' => true] + $pair];
            yield $name . 'Trim' => [$target, '<trim> ${sign}<if test="active">${digits}</if></trim>', ['active' => true] + $pair];
            yield $name . 'Comma' => [$target, '<trim prefixOverrides=",">,<if test="active">${sign}${digits}</if></trim>',
                ['active' => true] + $pair];
            yield $name . 'CommaLoop' => [$target, '<trim prefixOverrides=","><foreach collection="parts" open=",">${item}</foreach></trim>',
                ['parts' => ['$', '1', '0']]];
            yield $name . 'Literal' => [$target, '$<if test="active">1</if>0', ['active' => true]];
            yield $name . 'LiteralBranch' => [$target, '<if test="active">$<if test="wide">1</if></if>0', ['active' => true, 'wide' => true]];
            yield $name . 'Loop' => [$target, $loop, ['parts' => ['$', '', '1', '0']]];
            yield $name . 'Nested' => [$target, '<trim>' . $loop . '</trim>', ['parts' => ['$', '1', '0']]];
            yield $name . 'Item' => [$target, '<foreach collection="parts" separator=", ">${sign}${item}</foreach>',
                ['parts' => ['10'], 'sign' => '$']];
            yield $name . 'Separator' => [$target, '<foreach collection="parts" separator="1">${item}</foreach>',
                ['parts' => ['$', '0']]];
        }
    }

    /** @dataProvider suffixes */
    public function testOnlyTheCompletedNameCanResolveAGroupedNumber(?SqlDialect $target, string $suffix, array $args): void
    {
        $mapper = $this->mapper($target, '${prefix}' . $suffix, 2);
        foreach (['', 'price + ', 'price '] as $prefix) {
            try {
                $mapper->read(...(['prefix' => $prefix, 'id' => 1] + $args));
                self::fail('Expected an active slot after ' . $prefix);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
            }
        }
        foreach (['price', 'цена'] as $prefix) {
            self::assertSame([['n' => 57]], $mapper->read(...(['prefix' => $prefix, 'id' => 1] + $args)));
        }
    }

    public function testLaterIterationsAndPrefixedClausesStillRejectASeparateSlot(): void
    {
        foreach ([
            ['price<foreach collection="parts" separator=", ">${sign}${item}</foreach>', ['sign' => '$', 'parts' => ['10', '1']]],
            ['price<trim prefix="+">${sign}${digits}</trim>', ['sign' => '$', 'digits' => '10']],
            ['price<trim>${term}<foreach collection="parts">${item}</foreach></trim>', ['term' => ' + ', 'parts' => ['$', '10']]],
            ['price<if test="active">${term}</if>', ['active' => true, 'term' => '$10']],
        ] as [$sql, $args]) {
            $mapper = $this->mapper(SqlDialect::PgSql, $sql, 0);
            try {
                $mapper->read(...(['id' => 1] + $args));
                self::fail('Unexpected slot in ' . $sql);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
            }
        }
    }

    private function mapper(?SqlDialect $target, string $expression, int $expectedCalls): object
    {
        static $index = 0;
        $xml = '<mapper namespace="Test\Generated\PriceGroup' . ++$index . '" textSubstitution="raw">'
            . '<select id="read" resultType="array">SELECT ' . $expression . ' AS n FROM t WHERE id = #{id}</select></mapper>';
        $plan = (new MappingCompiler())->compileXml($xml, dialect: $target);
        GeneratedClasses::load((new StubGenerator())->generate($plan));
        $db = $this->createMock(Client::class);
        $db->expects(self::exactly($expectedCalls))->method('select')->willReturnCallback(
            static function (string $sql, ?array $bind): array {
                self::assertContains($sql, ['SELECT price$10 AS n FROM t WHERE id = :id', 'SELECT цена$10 AS n FROM t WHERE id = :id']);
                self::assertSame(['id' => 1], $bind);
                return [['n' => 57]];
            },
        );
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return ($plan->symbols->registry)::create($clients, new SessionContext());
    }
}

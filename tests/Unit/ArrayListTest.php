<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Util\ArrayList;
use PHPUnit\Framework\TestCase;

final class ArrayListTest extends TestCase
{
    /** @requires extension simplexml */
    public function testRemoveReturnsEvenAnObjectThatCastsToFalse(): void
    {
        $list = new ArrayList();
        $element = new \SimpleXMLElement('<empty/>');
        $list->set('0', $element);
        self::assertFalse($list->isEmpty());
        self::assertSame($element, $list->remove(0));
        self::assertTrue($list->isEmpty());
        self::assertNull($list->remove('0'));

        $list->set('', $element);
        $list->removeIf(static fn(string $key, object $item): bool => $key === '' && $item === $element);
        self::assertTrue($list->isEmpty());
    }
}

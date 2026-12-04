<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use MageOS\Redirect\Model\Import\Plan;
use MageOS\Redirect\Model\Import\Row;
use PHPUnit\Framework\TestCase;

/**
 * The small value objects. (The column list is checked where it is used: the export test asserts the
 * header, the import entity test the entity code.)
 */
class RowAndPlanTest extends TestCase
{
    public function testARowIsNumberedFromOneUnderTheHeaderAsCoreReportsIt(): void
    {
        $row = new Row(0, 'old', 'old', [1], 'manual');

        $this->assertSame(1, $row->number());
        $this->assertTrue($row->isValid());
        $this->assertFalse((new Row(4, 'old', 'old', [1], 'manual', errors: [__('x')]))->isValid());
    }

    public function testARowStartsFromTheFieldDefaults(): void
    {
        $row = new Row(2, 'Old', 'old', [1, 2], 'auto');

        $this->assertSame(3, $row->number());
        $this->assertSame('url', $row->targetType);
        $this->assertNull($row->targetPath);
        $this->assertNull($row->targetEntityId);
        $this->assertSame(301, $row->redirectType);
        $this->assertFalse($row->notFoundOnly);
        $this->assertTrue($row->isActive);
        $this->assertNull($row->expiresAt);
        $this->assertNull($row->comment);
        $this->assertSame([], $row->errors);
    }

    public function testAPlanIsValidOnlyWithoutProblems(): void
    {
        $this->assertTrue((new Plan())->isValid());
        $this->assertFalse((new Plan([3 => [__('x')]]))->isValid());
    }
}

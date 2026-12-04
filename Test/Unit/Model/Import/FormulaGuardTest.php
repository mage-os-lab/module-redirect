<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use MageOS\Redirect\Model\Import\FormulaGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A spreadsheet runs a cell that starts with `=`, `+`, `-` or `@` (or a tab or carriage return) as a
 * formula. Core's CSV writer covers the first three with a leading space; this class must cover the
 * rest with the same space, and must not touch the three core covers, or they would be escaped twice.
 */
class FormulaGuardTest extends TestCase
{
    /**
     * @dataProvider notCoveredByCore
     * @param string $value
     */
    #[DataProvider('notCoveredByCore')]
    public function testWhatCoreLeavesAloneGetsOneLeadingSpace(string $value): void
    {
        $this->assertSame(' ' . $value, (new FormulaGuard())->neutralise($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notCoveredByCore(): array
    {
        return [
            'at sign'         => ['@SUM(A1)'],
            'tab'             => ["\t=1+1"],
            'carriage return' => ["\r=1+1"],
        ];
    }

    /**
     * @dataProvider leftAlone
     * @param string $value
     */
    #[DataProvider('leftAlone')]
    public function testWhatCoreCoversAndPlainTextIsReturnedUnchanged(string $value): void
    {
        $this->assertSame($value, (new FormulaGuard())->neutralise($value));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function leftAlone(): array
    {
        return [
            'equals'       => ['=1+1'],
            'plus'         => ['+1'],
            'minus'        => ['-1'],
            'plain'        => ['old-page.html'],
            'empty'        => [''],
            'at in middle' => ['a@b'],
        ];
    }

    /**
     * @dataProvider restored
     * @param string $exported
     * @param string $original
     */
    #[DataProvider('restored')]
    public function testRestoreTakesOffTheOneSpaceAFormulaCharacterFollows(string $exported, string $original): void
    {
        $this->assertSame($original, (new FormulaGuard())->restore($exported));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function restored(): array
    {
        return [
            'equals'               => [' =SUM(A1)', '=SUM(A1)'],
            'plus'                 => [' +1', '+1'],
            'minus'                => [' - moved in 2024', '- moved in 2024'],
            'at'                   => [' @user', '@user'],
            'tab'                  => [" \tx", "\tx"],
            'carriage return'      => [" \rx", "\rx"],
            'two spaces'           => ['  =x', '  =x'],
            'space before text'    => [' note', ' note'],
            'no space'             => ['=x', '=x'],
            'a lone space'         => [' ', ' '],
            'empty'                => ['', ''],
        ];
    }

    public function testNeutraliseThenRestoreGivesBackTheOriginal(): void
    {
        $guard = new FormulaGuard();

        foreach (['@x', "\tx", "\rx", 'plain', ''] as $value) {
            $this->assertSame($value, $guard->restore($guard->neutralise($value)));
        }
    }
}

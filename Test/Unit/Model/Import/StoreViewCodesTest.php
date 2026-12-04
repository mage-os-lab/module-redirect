<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Import\StoreViewCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The store_view_code cell: `all` or store view codes, refused loudly when a code is unknown.
 */
class StoreViewCodesTest extends TestCase
{
    /**
     * @dataProvider cells
     * @param string $cell
     * @param int[] $expected
     */
    #[DataProvider('cells')]
    public function testACellNamesStoreViewIds(string $cell, array $expected): void
    {
        $this->assertSame($expected, $this->codes()->toIds($cell));
    }

    /**
     * @return array<string, array{0: string, 1: int[]}>
     */
    public static function cells(): array
    {
        return [
            'all'                    => ['all', [0]],
            'one code'               => ['default', [1]],
            'two codes, any order'   => ['german, default', [1, 2]],
            'case and spaces'        => [' ALL ', [0]],
            'repeats collapse'       => ['default,default', [1]],
            'all with a code'        => ['all,default', [0, 1]],
            'empty pieces ignored'   => ['default,,', [1]],
        ];
    }

    /**
     * @dataProvider unreadableCells
     * @param string $cell
     * @param string $expectedText
     */
    #[DataProvider('unreadableCells')]
    public function testAnEmptyOrUnknownCellIsRefusedWithWhatToUse(string $cell, string $expectedText): void
    {
        try {
            $this->codes()->toIds($cell);
            $this->fail('The cell was accepted.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($expectedText, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unreadableCells(): array
    {
        return [
            'empty'         => ['', '"store_view_code" is required'],
            'only commas'   => [' , ', '"store_view_code" is required'],
            'unknown'       => ['default,france', '"france", which is not a store code'],
            'lists choices' => ['france', 'one of: default, german'],
            'admin is not'  => ['admin', '"admin", which is not a store code'],
        ];
    }

    public function testTheRefusalsAreWordedExactly(): void
    {
        $messages = [];
        foreach (['', 'france, FRANCE, spain,default'] as $cell) {
            try {
                $this->codes()->toIds($cell);
                $this->fail('The cell was accepted.');
            } catch (LocalizedException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame(
            [
                '"store_view_code" is required: use "all" for every store, or list store codes separated by'
                . ' commas.',
                '"store_view_code" has "france", "spain", which is not a store code. Use "all" for every store,'
                . ' or one of: default, german.',
            ],
            $messages
        );
    }

    public function testAnAllCellWithTheCodesInReverseOrderIsSortedAndAnUnknownCodeKeepsTheOthersOut(): void
    {
        $this->assertSame([0, 1, 2], $this->codes()->toIds('german,default,all'));
        $this->assertSame([1, 2], $this->codes()->toIds('german,default,german'));
    }

    public function testTheStoreViewsAreAskedForWithoutTheAdminOneAndKeyedByCode(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('5');
        $manager = $this->createMock(StoreManagerInterface::class);
        $manager->expects($this->exactly(2))->method('getStores')->with(false, true)->willReturn(['default' => $store]);
        $codes = new StoreViewCodes($manager);

        $this->assertSame([5], $codes->toIds('default'));
        $this->assertSame('default', $codes->describe([5]));
    }

    public function testAStoreCodeThatIsANumberIsStillAName(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('5');
        $manager = $this->createStub(StoreManagerInterface::class);
        // PHP turns the numeric key 123 into an integer: the code comes back as a string all the same.
        $manager->method('getStores')->willReturn(['123' => $store]);
        $codes = new StoreViewCodes($manager);

        $this->assertSame('123', $codes->describe([5]));
        $this->assertSame('123', $codes->toCell([5]));
        $this->assertSame([5], $codes->toIds('123'));
    }

    public function testTheDescriptionSortsAndDropsRepeatedIds(): void
    {
        $this->assertSame('all, default, german', $this->codes()->describe([2, 1, 1, 0]));
        $this->assertSame('', $this->codes()->describe([]));
        $this->assertSame('', $this->codes()->toCell([]));
        $this->assertSame('default,german', $this->codes()->toCell([2, 1, 1]));
    }

    public function testIdsBecomeACellWithAllFirstAndUnknownIdsKeptAsNumbers(): void
    {
        $this->assertSame('all,default,german', $this->codes()->toCell([2, 1, 0]));
        $this->assertSame('default,9', $this->codes()->toCell([9, 1]));
        $this->assertSame('all, german', $this->codes()->describe([2, 0]));
    }

    /**
     * Store views default (1) and german (2); the admin store (0) is not among the real ones.
     *
     * @return StoreViewCodes
     */
    private function codes(): StoreViewCodes
    {
        $default = $this->createStub(StoreInterface::class);
        $default->method('getId')->willReturn('1');
        $german = $this->createStub(StoreInterface::class);
        $german->method('getId')->willReturn('2');

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(['default' => $default, 'german' => $german]);

        return new StoreViewCodes($storeManager);
    }
}

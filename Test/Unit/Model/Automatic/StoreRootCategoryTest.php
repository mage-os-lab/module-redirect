<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use Magento\Catalog\Model\Category;
use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Core's root category 0 is "the tree root" (1); a real root passes through.
 */
class StoreRootCategoryTest extends TestCase
{
    /**
     * @dataProvider groupRoots
     * @param string $stored What the group answers (store models answer numeric strings)
     * @param int $expected
     */
    #[DataProvider('groupRoots')]
    public function testTheGroupsRootIsTranslated(string $stored, int $expected): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getStoreGroupId')->willReturn('4');
        $group = $this->createStub(GroupInterface::class);
        $group->method('getRootCategoryId')->willReturn($stored);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->with(3)->willReturn($store);
        $storeManager->expects($this->once())->method('getGroup')->with('4')->willReturn($group);

        $this->assertSame($expected, (new StoreRootCategory($storeManager))->idFor(3));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function groupRoots(): array
    {
        return [
            'core 0 is the tree root' => [(string) Category::ROOT_CATEGORY_ID, Category::TREE_ROOT_ID],
            'a real root'             => ['2', 2],
            'another real root'       => ['17', 17],
        ];
    }

    /**
     * @dataProvider categoryTargets
     * @param string $stored The store's group root
     * @param int $categoryId A rule's target
     * @param int|null $expected
     */
    #[DataProvider('categoryTargets')]
    public function testCategoryZeroResolvesToTheTreeRootOnlyWhereTheStoreHasNoRootOfItsOwn(
        string $stored,
        int $categoryId,
        ?int $expected
    ): void {
        $this->assertSame($expected, $this->storeWithRoot($stored)->resolveTarget($categoryId, 3));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int|null}>
     */
    public static function categoryTargets(): array
    {
        return [
            'zero, in a store whose root is 0'     => ['0', 0, Category::TREE_ROOT_ID],
            'zero, in a store with a real root'    => ['2', 0, null],
            'another category, root 0'             => ['0', 12, 12],
            'another category, real root'          => ['2', 12, 12],
            'the store\'s own root stays itself'   => ['2', 2, 2],
        ];
    }

    /**
     * @dataProvider storesWithoutRoot
     * @param string $stored
     * @param bool $expected
     */
    #[DataProvider('storesWithoutRoot')]
    public function testAStoreHasNoRootOfItsOwnOnlyWhenItsGroupStoresZero(string $stored, bool $expected): void
    {
        $this->assertSame($expected, $this->storeWithRoot($stored)->hasNoRootOfItsOwn(3));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function storesWithoutRoot(): array
    {
        return ['core 0' => ['0', true], 'a real root' => ['2', false], 'another real root' => ['17', false]];
    }

    /**
     * @param string $stored
     * @return StoreRootCategory
     */
    private function storeWithRoot(string $stored): StoreRootCategory
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getStoreGroupId')->willReturn('4');
        $group = $this->createStub(GroupInterface::class);
        $group->method('getRootCategoryId')->willReturn($stored);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $storeManager->method('getGroup')->willReturn($group);

        return new StoreRootCategory($storeManager);
    }
}

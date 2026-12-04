<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Cms\Model\ResourceModel\Page as CmsPageResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Import\CategoryPaths;
use MageOS\Redirect\Model\Import\TargetReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The target cell: a path or URL as written, or a reference that must resolve, with a CMS identifier
 * that means two pages in the row's store views refused as ambiguous.
 */
class TargetReferenceTest extends TestCase
{
    /**
     * The store views each CMS lookup run was made for, by run.
     *
     * @var array<int, int[]>
     */
    private array $lookups = [];

    /**
     * @dataProvider plainTargets
     * @param string $cell
     * @param string|null $path
     */
    #[DataProvider('plainTargets')]
    public function testAPathOrUrlIsKeptAsWritten(string $cell, ?string $path): void
    {
        $this->assertSame(
            ['target_type' => 'url', 'target_path' => $path, 'target_entity_id' => null],
            $this->reference()->resolve($cell, [1])
        );
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function plainTargets(): array
    {
        return [
            'path'              => ['new-page.html', 'new-page.html'],
            'url'               => [' https://example.com/x?a=1 ', 'https://example.com/x?a=1'],
            'capture'           => ['new/$1', 'new/$1'],
            'empty (a 410 row)' => ['', null],
        ];
    }

    public function testAProductIsResolvedBySku(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->once())->method('getIdBySku')->with('SKU 1')->willReturn('42');

        $this->assertSame(
            ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42],
            $this->reference($products)->resolve('product:SKU 1', [1])
        );
    }

    public function testAnUnknownSkuIsRefused(): void
    {
        $products = $this->createStub(ProductResource::class);
        $products->method('getIdBySku')->willReturn(false);

        $this->assertRefused('no product has that SKU', $this->reference($products), 'product:NOPE');
    }

    public function testACategoryMustExist(): void
    {
        $categories = $this->createStub(CategoryResource::class);
        $categories->method('checkId')->willReturnCallback(static fn ($id) => $id === 7 ? '7' : false);
        $reference = $this->reference(null, $categories);

        $this->assertSame(7, $reference->resolve('category:7', [1])['target_entity_id']);
        $this->assertRefused('no category has that ID', $reference, 'category:8');
    }

    public function testCategoryZeroIsAcceptedWithoutLookingItUpAndLeftToTheValidator(): void
    {
        $categories = $this->createMock(CategoryResource::class);
        $categories->expects($this->never())->method('checkId');

        $this->assertSame(
            ['target_type' => 'category', 'target_path' => null, 'target_entity_id' => 0],
            $this->reference(null, $categories)->resolve('category:0', [1])
        );
    }

    /**
     * @dataProvider namePaths
     * @param string $cell
     * @param int $id
     */
    #[DataProvider('namePaths')]
    public function testACategoryNamePathIsResolvedThroughTheCategoryPaths(string $cell, int $id): void
    {
        $paths = $this->createMock(CategoryPaths::class);
        $paths->expects($this->once())->method('idsFor')->willReturn([$id]);
        $categories = $this->createMock(CategoryResource::class);
        $categories->expects($this->never())->method('checkId');

        $this->assertSame(
            ['target_type' => 'category', 'target_path' => null, 'target_entity_id' => $id],
            $this->reference(null, $categories, null, $paths)->resolve($cell, [1])
        );
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function namePaths(): array
    {
        return [
            'a path'              => ['category:Default Category/Men/Shirts', 5],
            'any case of the key' => ['CATEGORY:Default Category', 2],
            'a name with a slash' => ['category:Default Category/Pants\\/Shorts', 8],
            'a name of digits and text' => ['category:2024 sale', 9],
        ];
    }

    public function testThePathIsHandedOverAsWrittenAfterTheColon(): void
    {
        $paths = $this->createMock(CategoryPaths::class);
        $paths->expects($this->once())->method('idsFor')->with('Default Category/Pants\\/Shorts')->willReturn([8]);

        $this->reference(null, null, null, $paths)->resolve('category: Default Category/Pants\\/Shorts ', [1]);
    }

    public function testDigitsOnlyIsAnIdEvenWhenACategoryIsNamedThat(): void
    {
        $paths = $this->createMock(CategoryPaths::class);
        $paths->expects($this->never())->method('idsFor');
        $categories = $this->createStub(CategoryResource::class);
        $categories->method('checkId')->willReturn(true);

        $this->assertSame(
            12,
            $this->reference(null, $categories, null, $paths)->resolve('category:12', [1])['target_entity_id']
        );
    }

    public function testAnUnknownNamePathIsRefusedNamingIt(): void
    {
        $this->assertRefused(
            '"target" "category:Default Category/Nope": no category has that name path.',
            $this->reference(),
            'category:Default Category/Nope'
        );
    }

    public function testAnAmbiguousNamePathIsRefusedNamingItAndTheMatchingIds(): void
    {
        $paths = $this->createStub(CategoryPaths::class);
        $paths->method('idsFor')->willReturn([5, 9]);

        $this->assertRefused(
            '"target" "category:Default Category/Men" is ambiguous: more than one category has that name path'
            . ' (category IDs 5, 9).',
            $this->reference(null, null, null, $paths),
            'category:Default Category/Men'
        );
    }

    public function testAnEmptyCategoryReferenceIsRefused(): void
    {
        $this->assertRefused('"category:" needs a category ID or a name path', $this->reference(), 'category:');
    }

    public function testNothingIsCreatedForAnUnknownPath(): void
    {
        $this->assertRefused('no category has that name path', $this->reference(), 'category:Brand New/Child');
    }

    public function testOnlyACategoryWhoseNamePathIsSharedIsReportedAsAmbiguous(): void
    {
        $paths = $this->createStub(CategoryPaths::class);
        $paths->method('pathOf')->willReturnCallback(static fn (int $id): ?string => match ($id) {
            5       => 'Default Category/Men',
            7       => '2024',
            8, 9    => 'Shared',
            12, 13  => 'Shared ',
            default => null,
        });
        $byPath = ['Default Category/Men' => [5], '2024' => [7], 'Shared' => [8, 9], 'Shared ' => [12, 13]];
        $paths->method('idsFor')->willReturnCallback(static fn (string $path): array => $byPath[$path] ?? []);

        $ambiguous = $this->reference(null, null, null, $paths)->ambiguousCategories([
            $this->rule(1, 'category', 5),
            $this->rule(2, 'category', 7),
            $this->rule(3, 'category', 8),
            $this->rule(4, 'category', 9),
            $this->rule(5, 'category', 0),
            $this->rule(6, 'category', 1),
            $this->rule(7, 'product', 8),
            $this->rule(8, 'url', null, 'x'),
            $this->rule(9, 'category', 12),
            $this->rule(10, 'category', 13),
        ]);

        $this->assertSame(
            [3 => 8, 4 => 9],
            $ambiguous,
            'Unique, digits-only, space-padded, 0, the root and non-categories: none.'
        );
    }

    /**
     * @dataProvider exportedCategories
     * @param int $entityId
     * @param bool $namePaths
     * @param string $expected
     */
    #[DataProvider('exportedCategories')]
    public function testExportWritesACategoryAsItsNamePathOrItsId(
        int $entityId,
        bool $namePaths,
        string $expected
    ): void {
        $paths = $this->createStub(CategoryPaths::class);
        $paths->method('pathOf')->willReturnCallback(static fn (int $id): ?string => match ($id) {
            5       => 'Default Category/Men',
            6       => 'Default Category/Pants\\/Shorts',
            7       => '2024',
            8       => 'Shared',
            9       => 'Shared',
            10      => 'Default Category/Sale ',
            11      => ' Default Category/Sale',
            default => null,
        });
        $byPath = [
            'Default Category/Sale '         => [10],
            ' Default Category/Sale'         => [11],
            'Default Category/Men'           => [5],
            'Default Category/Pants\\/Shorts' => [6],
            '2024'                           => [7],
            'Shared'                         => [8, 9],
        ];
        $paths->method('idsFor')->willReturnCallback(static fn (string $path): array => $byPath[$path] ?? []);

        $cells = $this->reference(null, null, null, $paths)->formatAll(
            [$this->rule(1, 'category', $entityId)],
            $namePaths
        );

        $this->assertSame([1 => $expected], $cells);
    }

    /**
     * @return array<string, array{0: int, 1: bool, 2: string}>
     */
    public static function exportedCategories(): array
    {
        return [
            'name path mode'                  => [5, true, 'category:Default Category/Men'],
            'the escape is kept'              => [6, true, 'category:Default Category/Pants\\/Shorts'],
            'ID mode'                         => [5, false, 'category:5'],
            'a trailing space'                => [10, true, 'category:10'],
            'a leading space'                 => [11, true, 'category:11'],
            'category 0, name path mode'      => [0, true, 'category:0'],
            'category 0, ID mode'             => [0, false, 'category:0'],
            'the tree root has no path'       => [1, true, 'category:1'],
            'a path that reads as an ID'      => [7, true, 'category:7'],
            'a path two categories share'     => [8, true, 'category:8'],
            'a category with no path at all'  => [99, true, 'category:99'],
        ];
    }

    /**
     * @dataProvider emptyReferences
     * @param string $cell
     * @param string $expected
     */
    #[DataProvider('emptyReferences')]
    public function testAReferenceWithNothingAfterTheColonIsRefused(string $cell, string $expected): void
    {
        $this->assertRefused($expected, $this->reference(), $cell);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function emptyReferences(): array
    {
        return [
            'product'  => ['product:', 'needs a SKU'],
            'cms page' => ['cms_page: ', 'needs a page identifier'],
        ];
    }

    public function testACmsPageIsLookedUpInEachStoreViewOfTheRow(): void
    {
        $pages = $this->createMock(CmsPageResource::class);
        $pages->expects($this->exactly(2))
            ->method('checkIdentifier')
            ->willReturnCallback(static fn (string $identifier, int $storeId) => '5');

        $resolved = $this->reference(null, null, $pages)->resolve('cms_page:about', [1, 2]);

        $this->assertSame(5, $resolved['target_entity_id']);
    }

    public function testAllStoreViewsMeansEveryStoreViewNotJustTheAdminOne(): void
    {
        $looked = [];
        $pages  = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturnCallback(
            static function (string $identifier, int $storeId) use (&$looked): string {
                $looked[] = $storeId;

                return '5';
            }
        );

        $this->reference(null, null, $pages)->resolve('cms_page:about', [0]);

        $this->assertSame([1, 2], $looked);
    }

    public function testAnIdentifierThatIsADifferentPageInTwoStoreViewsIsAmbiguous(): void
    {
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturnCallback(
            static fn (string $identifier, int $storeId) => $storeId === 1 ? '5' : '6'
        );

        $this->assertRefused('is ambiguous', $this->reference(null, null, $pages), 'cms_page:about', [0]);
    }

    public function testAnIdentifierNoActivePageHasIsRefused(): void
    {
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturn(false);

        $this->assertRefused(
            'no active CMS page has that identifier',
            $this->reference(null, null, $pages),
            'cms_page:x'
        );
    }

    public function testAPageMissingFromOneStoreViewOnlyIsStillOnePage(): void
    {
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturnCallback(
            static fn (string $identifier, int $storeId) => $storeId === 1 ? '5' : false
        );

        $this->assertSame(5, $this->reference(null, null, $pages)->resolve('cms_page:about', [0])['target_entity_id']);
    }

    public function testExportWritesTheReferenceBackAndFindsTheSkusInOneLookup(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->once())
            ->method('getProductsSku')
            ->with([42, 43])
            ->willReturn([['entity_id' => '42', 'sku' => 'SKU 1']]);
        $pages = $this->createMock(CmsPageResource::class);
        $pages->expects($this->once())->method('getCmsPageIdentifierById')->with('5')->willReturn('about');

        $cells = $this->reference($products, null, $pages)->formatAll([
            $this->rule(1, 'product', 42),
            $this->rule(2, 'product', 43),
            $this->rule(3, 'category', 7),
            $this->rule(4, 'cms_page', 5),
            $this->rule(5, 'cms_page', 5),
            $this->rule(6, 'url', null, 'new/$1'),
            $this->rule(7, 'url', null, null),
        ]);

        $this->assertSame([
            1 => 'product:SKU 1',
            2 => 'product:#43',
            3 => 'category:7',
            4 => 'cms_page:about',
            5 => 'cms_page:about',
            6 => 'new/$1',
            7 => '',
        ], $cells);
    }

    /**
     * @dataProvider exactRefusals
     * @param string $cell
     * @param string $message
     * @param int[] $storeIds
     */
    #[DataProvider('exactRefusals')]
    public function testEveryRefusalIsWordedExactly(string $cell, string $message, array $storeIds = [1]): void
    {
        $products = $this->createStub(ProductResource::class);
        $products->method('getIdBySku')->willReturn(false);
        $categories = $this->createStub(CategoryResource::class);
        $categories->method('checkId')->willReturn(false);
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturnCallback(
            static fn (string $identifier, int $storeId) => $identifier === 'two' ? ($storeId === 1 ? '5' : '6') : false
        );

        try {
            $this->reference($products, $categories, $pages)->resolve($cell, $storeIds);
            $this->fail('"' . $cell . '" was accepted.');
        } catch (LocalizedException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: int[]}>
     */
    public static function exactRefusals(): array
    {
        return [
            'empty sku'      => ['product:', '"target" "product:" needs a SKU after the colon.'],
            'unknown sku'    => ['product:A B', '"target" "product:A B": no product has that SKU.'],
            'category name'  => [
                'category:women',
                '"target" "category:women": no category has that name path. Write it from the store\'s root'
                . ' category, as in category:Default Category/Men, with \\/ for a / inside a name; or use the ID.',
            ],
            'category 10x'   => [
                'category:1x',
                '"target" "category:1x": no category has that name path. Write it from the store\'s root'
                . ' category, as in category:Default Category/Men, with \\/ for a / inside a name; or use the ID.',
            ],
            'unknown cat'    => ['category:99', '"target" "category:99": no category has that ID.'],
            'empty page'     => ['cms_page:', '"target" "cms_page:" needs a page identifier after the colon.'],
            'unknown page'   => [
                'cms_page:nope',
                '"target" "cms_page:nope": no active CMS page has that identifier in the row\'s stores.',
            ],
            'ambiguous page' => [
                'cms_page:two',
                '"target" "cms_page:two" is ambiguous: the row\'s stores use different pages with that'
                . ' identifier (page IDs 5, 6). Give each store its own row.',
                [1, 2],
            ],
        ];
    }

    public function testAReferenceIsReadInAnyCaseWithSpacesAroundItsPartsAndAMultilineValue(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->once())->method('getIdBySku')->with('SKU')->willReturn('3');
        $categories = $this->createStub(CategoryResource::class);
        $categories->method('checkId')->willReturn(true);

        $this->assertSame(
            ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 3],
            $this->reference($products)->resolve('  PRODUCT: SKU ', [1])
        );
        $this->assertSame(
            ['target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12],
            $this->reference(null, $categories)->resolve('Category:12', [1])
        );
        $this->assertSame(
            'url',
            $this->reference()->resolve("xproduct:1\nproduct:2", [1])['target_type']
        );
    }

    public function testASkuOfZeroOrANegativeIdIsNotAProduct(): void
    {
        $products = $this->createStub(ProductResource::class);
        $products->method('getIdBySku')->willReturn('0');
        $this->assertRefused('no product has that SKU', $this->reference($products), 'product:X');

        $one = $this->createStub(ProductResource::class);
        $one->method('getIdBySku')->willReturn('1');
        $this->assertSame(1, $this->reference($one)->resolve('product:X', [1])['target_entity_id']);
    }

    public function testACmsPageIdOfOneIsAPageAndZeroIsNot(): void
    {
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturn('1');

        $this->assertSame(1, $this->reference(null, null, $pages)->resolve('cms_page:x', [1])['target_entity_id']);
    }

    public function testNamedStoreViewsAreLookedUpAsGivenAndAllMeansEveryOnePlusTheNamedOnes(): void
    {
        $asked = [];
        foreach ([[2, 1], [0, 7], [0, 1]] as $run => $stores) {
            $pages = $this->createStub(CmsPageResource::class);
            $pages->method('checkIdentifier')->willReturnCallback(
                function (string $identifier, int $storeId) use ($run): string {
                    $this->lookups[$run][] = $storeId;

                    return '5';
                }
            );
            $this->reference(null, null, $pages)->resolve('cms_page:about', $stores);
            $asked[$run] = $this->lookups[$run];
        }

        $this->assertSame([2, 1], $asked[0]);
        $this->assertSame([1, 2, 7], $asked[1]);
        $this->assertSame([1, 2], $asked[2], 'A store view named and covered by "all" is looked up once.');
    }

    public function testAnIdIsDigitsOnlyAnythingElseIsAPathAndRefusedAsOneWhenNoCategoryHasIt(): void
    {
        $categories = $this->createStub(CategoryResource::class);
        $categories->method('checkId')->willReturn(true);

        $this->assertRefused('no category has that name path', $this->reference(null, $categories), 'category:a1');
        $this->assertRefused('no category has that name path', $this->reference(null, $categories), 'category:1 2');
    }

    public function testExportLooksUpEachProductIdOnceInOrderAndAnEmptyEntityIdIsZero(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->once())->method('getProductsSku')->with([42, 43, 0])->willReturn([]);

        $cells = $this->reference($products)->formatAll([
            $this->rule(1, 'product', 42),
            $this->rule(2, 'product', 42),
            $this->rule(3, 'product', 43),
            $this->rule(4, 'product', null),
            $this->rule(5, 'category', null),
        ]);

        $this->assertSame(
            [1 => 'product:#42', 2 => 'product:#42', 3 => 'product:#43', 4 => 'product:#0', 5 => 'category:0'],
            $cells
        );
    }

    public function testWithNoStoreViewsAtAllTheAdminStoreIsLookedUpForAll(): void
    {
        $looked  = [];
        $pages   = $this->createStub(CmsPageResource::class);
        $pages->method('checkIdentifier')->willReturnCallback(
            static function (string $identifier, int $storeId) use (&$looked): string {
                $looked[] = $storeId;

                return '5';
            }
        );
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStores')->willReturn([]);

        (new TargetReference(
            $this->createStub(ProductResource::class),
            $this->createStub(CategoryResource::class),
            $pages,
            $manager,
            $this->createStub(CategoryPaths::class)
        ))->resolve('cms_page:about', [0]);

        $this->assertSame([0], $looked);
    }

    public function testExportMarksEntitiesThatNoLongerExistAndKeepsWhatItCanFind(): void
    {
        $products = $this->createStub(ProductResource::class);
        $products->method('getProductsSku')->willReturn([]);
        $pages = $this->createStub(CmsPageResource::class);
        $pages->method('getCmsPageIdentifierById')->willReturnCallback(
            static fn (string $id) => $id === '5' ? false : ($id === '6' ? null : 'found')
        );

        $cells = $this->reference($products, null, $pages)->formatAll([
            $this->rule(1, 'cms_page', 5),
            $this->rule(2, 'cms_page', 6),
            $this->rule(3, 'cms_page', 7),
            $this->rule(4, 'category', 0),
        ]);

        $this->assertSame(
            [1 => 'cms_page:#5', 2 => 'cms_page:#6', 3 => 'cms_page:found', 4 => 'category:0'],
            $cells
        );
    }

    public function testExportAsksForNoSkusWhenNoRuleTargetsAProduct(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->never())->method('getProductsSku');

        $cells = $this->reference($products)->formatAll([$this->rule(1, 'url', null, 'a')]);

        $this->assertSame([1 => 'a'], $cells);
    }

    public function testExportLooksEachProductUpOnceAndNamesTheMissingOneByItsId(): void
    {
        $products = $this->createMock(ProductResource::class);
        $products->expects($this->once())
            ->method('getProductsSku')
            ->with([42])
            ->willReturn([['entity_id' => '42', 'sku' => 'S']]);

        $cells = $this->reference($products)->formatAll([
            $this->rule(1, 'product', 42),
            $this->rule(2, 'product', 42),
            $this->rule(3, 'category', 42),
        ]);

        $this->assertSame([1 => 'product:S', 2 => 'product:S', 3 => 'category:42'], $cells);
    }

    public function testAnExportedReferenceToAMissingProductIsRefusedByNameOnImport(): void
    {
        $products = $this->createStub(ProductResource::class);
        $products->method('getIdBySku')->willReturn(false);

        $this->assertRefused('no product has that SKU', $this->reference($products), 'product:#43');
    }

    /**
     * @param string $expected
     * @param TargetReference $reference
     * @param string $cell
     * @param int[] $storeIds
     * @return void
     */
    private function assertRefused(
        string $expected,
        TargetReference $reference,
        string $cell,
        array $storeIds = [1]
    ): void {
        try {
            $reference->resolve($cell, $storeIds);
            $this->fail('"' . $cell . '" was accepted.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    /**
     * @param int $id
     * @param string $type
     * @param int|null $entityId
     * @param string|null $path
     * @return RedirectInterface
     */
    private function rule(int $id, string $type, ?int $entityId, ?string $path = null): RedirectInterface
    {
        $rule = $this->createStub(RedirectInterface::class);
        $rule->method('getRedirectId')->willReturn($id);
        $rule->method('getTargetType')->willReturn($type);
        $rule->method('getTargetEntityId')->willReturn($entityId);
        $rule->method('getTargetPath')->willReturn($path);

        return $rule;
    }

    /**
     * @param ProductResource|null $products
     * @param CategoryResource|null $categories
     * @param CmsPageResource|null $pages
     * @param CategoryPaths|null $paths
     * @return TargetReference
     */
    private function reference(
        ?ProductResource $products = null,
        ?CategoryResource $categories = null,
        ?CmsPageResource $pages = null,
        ?CategoryPaths $paths = null
    ): TargetReference {
        $one = $this->createStub(StoreInterface::class);
        $one->method('getId')->willReturn('1');
        $two = $this->createStub(StoreInterface::class);
        $two->method('getId')->willReturn('2');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([1 => $one, 2 => $two]);

        return new TargetReference(
            $products ?? $this->createStub(ProductResource::class),
            $categories ?? $this->createStub(CategoryResource::class),
            $pages ?? $this->createStub(CmsPageResource::class),
            $storeManager,
            $paths ?? $this->createStub(CategoryPaths::class)
        );
    }
}

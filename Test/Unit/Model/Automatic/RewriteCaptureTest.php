<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use Magento\Store\Api\Data\GroupInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Model\Automatic\CategoryChooser;
use MageOS\Redirect\Model\Automatic\RewriteCapture;
use MageOS\Redirect\Model\Automatic\RuleCreator;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Config;
use PHPUnit\Framework\TestCase;

/**
 * Reading what a product operation removes, and keeping only what really went (PLAN-I §6.8;
 * AC-22 to AC-25).
 *
 * Store views: 1 and 2 on website 1, 3 on website 2. Removed products are kept in the views
 * listed in $enabled.
 */
class RewriteCaptureTest extends TestCase
{
    /**
     * Store views with `removed_products` on.
     *
     * @var int[]
     */
    private array $enabled = [1, 2, 3];

    /**
     * Store views with the module's main switch on.
     *
     * @var int[]
     */
    private array $switchedOn = [1, 2, 3];

    /**
     * What the rewrite finder answers, call by call: each a list of
     * [product, store, path, category|null].
     *
     * @var array<int, array<int, array{0: int, 1: int, 2: string, 3: int|null}>>
     */
    private array $finds = [];

    /**
     * The criteria the finder was asked with.
     *
     * @var array<int, mixed[]>
     */
    private array $asked = [];

    /**
     * What the chooser answers: "product/store" => category.
     *
     * @var array<string, int>
     */
    private array $choices = [];

    /**
     * What the rule creator received.
     *
     * @var mixed[][]|null
     */
    private ?array $created = null;

    public function testTheRewritesOfTheEnabledStoreViewsAreCapturedWithTheirCategory(): void
    {
        $this->enabled = [1, 3];
        $this->finds[] = [[5, 1, 'shoe.html', null], [5, 3, 'shoe.html', 17]];
        $this->finds[] = [];
        $this->choices = ['5/1' => 9, '5/3' => 17];
        $capture = $this->capture();

        $capture->capture('delete:5', [5]);
        $capture->flush('delete:5');

        $this->assertSame(
            ['entity_id' => [5], 'entity_type' => 'product', 'store_id' => [1, 3]],
            $this->asked[0]
        );
        $this->assertSame([
            ['product_id' => 5, 'store_id' => 1, 'request_path' => 'shoe.html', 'category_id' => 9],
            ['product_id' => 5, 'store_id' => 3, 'request_path' => 'shoe.html', 'category_id' => 17],
        ], $this->created);
    }

    public function testWithTheSwitchOffEverywhereNothingIsRead(): void
    {
        $this->enabled = [];
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->never())->method('findAllByData');

        $capture = $this->capture($finder);
        $capture->capture('delete:5', [5]);

        $this->assertSame(0, $capture->flush('delete:5'));
        $this->assertNull($this->created);
    }

    public function testAStoreViewWithRedirectsSwitchedOffIsNotCapturedEvenWithRemovedProductsOn(): void
    {
        $this->switchedOn = [1, 3];
        $this->finds[]    = [];

        $this->capture()->capture('delete:5', [5]);

        $this->assertSame([1, 3], $this->asked[0]['store_id']);
    }

    public function testIsActiveAnywhereNeedsBothSwitchesInOneStoreViewAndReadsNothing(): void
    {
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->never())->method('findAllByData');

        $this->switchedOn = [1];
        $this->enabled    = [2];
        $this->assertFalse($this->capture($finder)->isActiveAnywhere());

        $this->enabled = [1];
        $this->assertTrue($this->capture($finder)->isActiveAnywhere());

        $this->switchedOn = [];
        $this->assertFalse($this->capture($finder)->isActiveAnywhere());
    }

    public function testDiscardDropsAStaleCaptureSoALaterFlushCreatesNothing(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null]];
        $capture = $this->capture();
        $capture->capture('save:5', [5]);

        $capture->discard('save:5');

        $this->assertSame(0, $capture->flush('save:5', false));
        $this->assertNull($this->created);
    }

    public function testDiscardLeavesOtherOperationsAlone(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null]];
        $capture = $this->capture();
        $capture->capture('save:5', [5]);

        $capture->discard('save:6');

        $this->assertSame(1, $capture->flush('save:5', false));
    }

    public function testEveryCaptureStartsWithAFreshChooserMemo(): void
    {
        $this->finds[] = [];
        $this->finds[] = [];
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->exactly(2))->method('_resetState');
        $capture = $this->capture(null, $chooser);

        $capture->capture('save:5', [5]);
        $capture->capture('save:6', [6]);
    }

    public function testOnlyTheStoreViewsAskedForAreRead(): void
    {
        $this->finds[] = [];

        $this->capture()->capture('websites', [5, 6], [2, 3, 9]);

        $this->assertSame([2, 3], $this->asked[0]['store_id']);
        $this->assertSame([5, 6], $this->asked[0]['entity_id']);
    }

    public function testNoProductsAreNoQuery(): void
    {
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->never())->method('findAllByData');

        $this->capture($finder)->capture('x', [0, -1]);
    }

    public function testAPathThatSurvivedTheOperationCreatesNoRule(): void
    {
        $this->finds[] = [[5, 1, 'Kept.html', null], [5, 1, 'gone.html', null]];
        $this->finds[] = [[5, 1, 'KEPT.HTML', null], [5, 2, 'gone.html', null]];
        $this->choices = ['5/1' => 9];
        $capture = $this->capture();

        $capture->capture('save:5', [5]);
        $created = $capture->flush('save:5');

        $this->assertSame(1, $created);
        $this->assertSame('gone.html', $this->created[0]['request_path'] ?? null);
    }

    public function testWhenEveryPathSurvivedNothingIsCreatedAndZeroIsReturned(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null]];
        $this->finds[] = [[5, 1, 'a.html', null]];
        $capture = $this->capture();

        $capture->capture('save:5', [5]);

        $this->assertSame(0, $capture->flush('save:5'));
        $this->assertNull($this->created);
    }

    public function testTheChooserIsToldWhichProductsToLoadOnceAndGetsTheUrlsOwnCategory(): void
    {
        $this->finds[] = [[5, 1, 'a.html', 17], [6, 1, 'b.html', null], [5, 2, 'c.html', null]];
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->once())->method('preload')->with($this->identicalTo([5, 6, 5]));
        $asked = [];
        $chooser->expects($this->exactly(3))->method('choose')->willReturnCallback(
            function (int $product, int $store, ?int $own) use (&$asked): ?array {
                $asked[] = [$product, $store, $own];

                return null;
            }
        );

        $this->capture(null, $chooser)->capture('import', [5, 6]);

        $this->assertSame([[5, 1, 17], [6, 1, null], [5, 2, null]], $asked);
    }

    public function testWithoutVerificationEveryCapturedPathBecomesARuleAndTheRewritesAreNotReRead(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null], [6, 1, 'b.html', null]];
        $this->choices = ['5/1' => 9, '6/1' => 9];
        $capture = $this->capture();

        $capture->capture('import', [5, 6]);
        $capture->flush('import', false);

        $this->assertCount(1, $this->asked);
        $this->assertCount(2, $this->created ?? []);
    }

    public function testAProductWithNoReachableCategoryTargetsTheStoreViewsRootCategory(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null], [5, 3, 'a.html', null]];

        $capture = $this->capture();
        $capture->capture('import', [5]);
        $capture->flush('import', false);

        $this->assertSame([21, 23], array_column($this->created ?? [], 'category_id'));
    }

    public function testFlushingWhatWasNeverCapturedDoesNothing(): void
    {
        $this->assertSame(0, $this->capture()->flush('nothing'));
        $this->assertNull($this->created);
    }

    public function testAFlushedCaptureIsGone(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null]];
        $capture = $this->capture();
        $capture->capture('import', [5]);
        $capture->flush('import', false);
        $this->created = null;

        $this->assertSame(0, $capture->flush('import', false));
        $this->assertNull($this->created);
    }

    public function testCapturingAgainReplacesWhatWasLeftBehind(): void
    {
        $this->finds[] = [[5, 1, 'old.html', null]];
        $this->finds[] = [[6, 1, 'new.html', null]];
        $capture = $this->capture();

        $capture->capture('import', [5]);
        $capture->capture('import', [6]);
        $capture->flush('import', false);

        $this->assertSame(['new.html'], array_column($this->created ?? [], 'request_path'));
    }

    public function testACaptureThatFoundNothingReplacesAnEarlierOne(): void
    {
        $this->finds[] = [[5, 1, 'old.html', null]];
        $this->finds[] = [];
        $capture = $this->capture();

        $capture->capture('import', [5]);
        $capture->capture('import', [6]);

        $this->assertSame(0, $capture->flush('import', false));
    }

    public function testResetDropsUnflushedCaptures(): void
    {
        $this->finds[] = [[5, 1, 'a.html', null]];
        $capture = $this->capture();
        $capture->capture('import', [5]);

        $capture->_resetState();

        $this->assertSame(0, $capture->flush('import', false));
    }

    public function testStoreIdsOfWebsitesListsTheirStoreViews(): void
    {
        $capture = $this->capture();

        $this->assertSame([1, 2], $capture->storeIdsOfWebsites([1]));
        $this->assertSame([3], $capture->storeIdsOfWebsites(['2']));
        $this->assertSame([1, 2, 3], $capture->storeIdsOfWebsites([1, 2]));
        $this->assertSame([], $capture->storeIdsOfWebsites([]));
    }

    /**
     * @param UrlFinderInterface|null $finder
     * @param CategoryChooser|null $chooser
     * @return RewriteCapture
     */
    private function capture(?UrlFinderInterface $finder = null, ?CategoryChooser $chooser = null): RewriteCapture
    {
        $this->asked   = [];
        $this->created = null;

        $config = $this->createStub(Config::class);
        $config->method('isEnabled')->willReturnCallback(
            fn (int $storeId): bool => \in_array($storeId, $this->switchedOn, true)
        );
        $config->method('isRemovedProductRedirectEnabled')->willReturnCallback(
            fn (int $storeId): bool => \in_array($storeId, $this->enabled, true)
        );

        $stores = [];
        foreach ([1 => 1, 2 => 1, 3 => 2] as $id => $website) {
            $store = $this->createStub(StoreInterface::class);
            // Store models answer numeric strings.
            $store->method('getId')->willReturn((string) $id);
            $store->method('getWebsiteId')->willReturn((string) $website);
            $store->method('getStoreGroupId')->willReturn(10 + $id);
            $stores[$id] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);
        $storeManager->method('getStore')->willReturnCallback(static fn (int $id): StoreInterface => $stores[$id]);
        $storeManager->method('getGroup')->willReturnCallback(function (string $groupId): GroupInterface {
            $group = $this->createStub(GroupInterface::class);
            $group->method('getRootCategoryId')->willReturn((string) (10 + (int) $groupId));

            return $group;
        });

        if ($finder === null) {
            $finder = $this->createStub(UrlFinderInterface::class);
            $finder->method('findAllByData')->willReturnCallback(function (array $criteria): array {
                $this->asked[] = $criteria;
                $rewrites      = [];
                foreach (array_shift($this->finds) ?? [] as [$product, $store, $path, $category]) {
                    $rewrite = $this->createStub(UrlRewrite::class);
                    $rewrite->method('getEntityId')->willReturn($product);
                    $rewrite->method('getStoreId')->willReturn($store);
                    $rewrite->method('getRequestPath')->willReturn($path);
                    $rewrite->method('getMetadata')->willReturn($category === null ? [] : ['category_id' => $category]);
                    $rewrites[] = $rewrite;
                }

                return $rewrites;
            });
        }

        if ($chooser === null) {
            $chooser = $this->createStub(CategoryChooser::class);
            $chooser->method('choose')->willReturnCallback(
                function (int $product, int $store): ?array {
                    $id = $this->choices[$product . '/' . $store] ?? null;

                    return $id === null ? null : ['category_id' => $id, 'request_path' => 'c.html'];
                }
            );
        }

        $creator = $this->createStub(RuleCreator::class);
        $creator->method('create')->willReturnCallback(function (array $entries): int {
            $this->created = $entries;

            return \count($entries);
        });

        return new RewriteCapture(
            $config,
            $storeManager,
            $finder,
            $chooser,
            $creator,
            new StoreRootCategory($storeManager)
        );
    }
}

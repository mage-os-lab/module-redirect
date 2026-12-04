<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Observer\Automatic;

use Magento\Catalog\Model\Product;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\Redirect\Model\Automatic\RewriteCapture;
use MageOS\Redirect\Observer\Automatic\CaptureImportDeletes;
use MageOS\Redirect\Observer\Automatic\CaptureProductRewrites;
use MageOS\Redirect\Observer\Automatic\CreateImportRules;
use MageOS\Redirect\Observer\Automatic\CreateProductRules;
use PHPUnit\Framework\TestCase;

/**
 * The single-save and import capture points (PLAN-I §6.8; AC-23, AC-24, AC-25).
 */
class ProductObserversTest extends TestCase
{
    public function testHidingAProductCapturesItsStoreViewsAtAllStoreViews(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('capture')
            ->with('save:12', $this->identicalTo([12]), $this->identicalTo([1, 2]));

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 1, storeId: 0, storeIds: [1, 2]))
        );
    }

    public function testHidingAProductAtAStoreViewCapturesOnlyThatStoreView(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('capture')
            ->with('save:12', $this->identicalTo([12]), $this->identicalTo([2]));

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 1, storeId: 2, storeIds: [1, 2]))
        );
    }

    public function testRemovingAWebsiteCapturesItsStoreViews(): void
    {
        $capture = $this->capture();
        $capture->method('storeIdsOfWebsites')->with($this->identicalTo([2]))->willReturn([3]);
        $capture->expects($this->once())->method('capture')
            ->with('save:12', $this->identicalTo([12]), $this->identicalTo([3]));

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 4, websites: [1], original: [1, 2]))
        );
    }

    public function testBothReasonsTogetherCaptureEachStoreViewOnce(): void
    {
        $capture = $this->capture();
        $capture->method('storeIdsOfWebsites')->willReturn([1, 3]);
        $capture->expects($this->once())->method('capture')
            ->with('save:12', $this->identicalTo([12]), $this->identicalTo([1, 3, 2]));

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 1, storeIds: [1, 2], websites: [1], original: [1, 2]))
        );
    }

    public function testAVisibleProductWithSameWebsitesCapturesNothing(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 4, websites: [1, 2], original: [2, 1]))
        );
    }

    public function testAVisibleProductWithSameWebsitesDiscardsAStaleCapture(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->once())->method('discard')->with('save:12');

        (new CaptureProductRewrites($capture))->execute(
            $this->event($this->product(visibility: 4, websites: [1], original: [1]))
        );
    }

    public function testWithCaptureOffTheProductIsNotReadAndStaleStateIsDiscarded(): void
    {
        $capture = $this->capture(false);
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->never())->method('storeIdsOfWebsites');
        $capture->expects($this->once())->method('discard')->with('save:12');

        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn('12');
        $product->expects($this->never())->method('getOrigData');
        $product->expects($this->never())->method('getWebsiteIds');
        $product->expects($this->never())->method('getStoreIds');
        $product->expects($this->never())->method('getVisibility');

        (new CaptureProductRewrites($capture))->execute($this->event($product));
    }

    public function testANewProductHasNothingToCapture(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');

        (new CaptureProductRewrites($capture))->execute($this->event($this->product(id: 0, visibility: 1)));
        (new CaptureProductRewrites($capture))->execute(new Observer(['event' => new Event()]));
    }

    public function testTheRulesAreMadeAfterTheSaveCommits(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('flush')->with('save:12');

        (new CreateProductRules($capture))->execute($this->event($this->product()));
    }

    public function testNoProductNoFlush(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('flush');

        (new CreateProductRules($capture))->execute(new Observer(['event' => new Event()]));
        (new CreateProductRules($capture))->execute($this->event($this->product(id: 0)));
    }

    public function testAnImportDeleteCapturesTheDeletedIds(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('capture')->with('import', $this->identicalTo([3, 4]));

        (new CaptureImportDeletes($capture))->execute(
            new Observer(['event' => new Event(['ids_to_delete' => [3, 4]])])
        );
    }

    public function testTheImportsRulesAreMadeWithoutReCheckingCoresDeletion(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('flush')->with('import', false);

        (new CreateImportRules($capture))->execute(new Observer(['event' => new Event()]));
    }

    /**
     * @return RewriteCapture&\PHPUnit\Framework\MockObject\MockObject
     */
    private function capture(bool $active = true): RewriteCapture
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->method('isActiveAnywhere')->willReturn($active);

        return $capture;
    }

    /**
     * @param Product $product
     * @return Observer
     */
    private function event(Product $product): Observer
    {
        return new Observer(['event' => new Event(['product' => $product])]);
    }

    /**
     * @param int $id
     * @param int $visibility
     * @param int $storeId
     * @param int[] $storeIds
     * @param int[] $websites
     * @param int[] $original
     * @return Product
     */
    private function product(
        int $id = 12,
        int $visibility = 4,
        int $storeId = 0,
        array $storeIds = [1],
        array $websites = [1],
        array $original = [1]
    ): Product {
        $product = $this->createStub(Product::class);
        // Core's getters answer numeric strings as often as ints.
        $product->method('getId')->willReturn((string) $id);
        $product->method('getVisibility')->willReturn((string) $visibility);
        $product->method('getStoreId')->willReturn((string) $storeId);
        $product->method('getStoreIds')->willReturn($storeIds);
        $product->method('getWebsiteIds')->willReturn(array_map('strval', $websites));
        $product->method('getOrigData')->willReturn(array_map('strval', $original));

        return $product;
    }
}

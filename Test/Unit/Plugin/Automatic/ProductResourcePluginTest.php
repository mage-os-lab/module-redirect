<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Plugin\Automatic;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\DataObject;
use MageOS\Redirect\Model\Automatic\RewriteCapture;
use MageOS\Redirect\Plugin\Automatic\ProductResourcePlugin;
use PHPUnit\Framework\TestCase;

/**
 * A deletion reads the product's rewrites before and makes the rules after (PLAN-I §6.8; AC-22, AC-25).
 */
class ProductResourcePluginTest extends TestCase
{
    public function testTheRewritesAreCapturedBeforeTheDeletionUnderTheProductsName(): void
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->method('isActiveAnywhere')->willReturn(true);
        $capture->expects($this->once())->method('capture')->with('delete:12', $this->identicalTo([12]));

        $result = (new ProductResourcePlugin($capture))
            ->beforeDelete($this->createStub(ProductResource::class), new DataObject(['id' => '12']));

        $this->assertNull($result);
    }

    public function testWithCaptureOffNothingIsCapturedAndStaleStateIsDiscarded(): void
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->method('isActiveAnywhere')->willReturn(false);
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->once())->method('discard')->with('delete:12');

        (new ProductResourcePlugin($capture))
            ->beforeDelete($this->createStub(ProductResource::class), new DataObject(['id' => 12]));
    }

    public function testTheRulesAreMadeAfterTheDeletionAndTheResultIsPassedOn(): void
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->expects($this->once())->method('flush')->with('delete:12');
        $resource = $this->createStub(ProductResource::class);

        $result = (new ProductResourcePlugin($capture))
            ->afterDelete($resource, $resource, new DataObject(['id' => 12]));

        $this->assertSame($resource, $result);
    }

    public function testAProductWithoutAnIdIsLeftAlone(): void
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->never())->method('flush');
        $plugin = new ProductResourcePlugin($capture);
        $resource = $this->createStub(ProductResource::class);

        $plugin->beforeDelete($resource, new DataObject());
        $plugin->afterDelete($resource, null, new DataObject());
    }
}

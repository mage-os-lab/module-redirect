<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Plugin\Automatic;

use Magento\Catalog\Model\Product\Action;
use MageOS\Redirect\Model\Automatic\RewriteCapture;
use MageOS\Redirect\Plugin\Automatic\ProductActionPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mass visibility updates and website removals (PLAN-I §6.8; AC-24, AC-25).
 */
class ProductActionPluginTest extends TestCase
{
    public function testNotVisibleIndividuallyAtAStoreViewCapturesThatStoreView(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('capture')
            ->with('attributes', $this->identicalTo([4, 5]), $this->identicalTo([2]));

        $this->plugin($capture)->beforeUpdateAttributes($this->action(), [4, 5], ['visibility' => '1'], '2');
    }

    /**
     * @dataProvider updatesThatRemoveNoRewrites
     * @param mixed[] $attributes
     * @param int $storeId
     */
    #[DataProvider('updatesThatRemoveNoRewrites')]
    public function testOtherAttributeUpdatesCaptureNothing(array $attributes, int $storeId): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');

        $this->plugin($capture)->beforeUpdateAttributes($this->action(), [4], $attributes, $storeId);
    }

    /**
     * @return array<string, array{0: mixed[], 1: int}>
     */
    public static function updatesThatRemoveNoRewrites(): array
    {
        return [
            'visible in catalog'                      => [['visibility' => '2'], 2],
            'another attribute'                       => [['status' => '2'], 2],
            'All Store Views, where core deletes none' => [['visibility' => '1'], 0],
        ];
    }

    public function testTheAttributeRulesAreMadeAfterTheUpdate(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('flush')->with('attributes');
        $action = $this->action();

        $this->assertSame($action, $this->plugin($capture)->afterUpdateAttributes($action, $action, [4], [], 1));
    }

    public function testRemovingWebsitesCapturesTheirStoreViews(): void
    {
        $capture = $this->capture();
        $capture->method('storeIdsOfWebsites')->with($this->identicalTo([2]))->willReturn([3, 4]);
        $capture->expects($this->once())->method('capture')
            ->with('websites', $this->identicalTo([4, 5]), $this->identicalTo([3, 4]));

        $this->plugin($capture)->beforeUpdateWebsites($this->action(), [4, 5], [2], 'remove');
    }

    /**
     * @dataProvider websiteChangesThatRemoveNothing
     * @param int[] $websiteIds
     * @param string $type
     */
    #[DataProvider('websiteChangesThatRemoveNothing')]
    public function testAddingWebsitesOrNoneCapturesNothing(array $websiteIds, string $type): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');

        $this->plugin($capture)->beforeUpdateWebsites($this->action(), [4], $websiteIds, $type);
    }

    /**
     * @return array<string, array{0: int[], 1: string}>
     */
    public static function websiteChangesThatRemoveNothing(): array
    {
        return ['add' => [[2], 'add'], 'no websites' => [[], 'remove']];
    }

    public function testTheWebsiteRulesAreMadeWithoutReCheckingCoresOwnRemoval(): void
    {
        $capture = $this->capture();
        $capture->expects($this->once())->method('flush')->with('websites', false);
        $action = $this->action();

        $this->assertSame($action, $this->plugin($capture)->afterUpdateWebsites($action, $action, [4], [2], 'remove'));
    }

    public function testASkippedAttributeUpdateDiscardsAStaleCapture(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->exactly(2))->method('discard')->with('attributes');

        $plugin = $this->plugin($capture);
        $plugin->beforeUpdateAttributes($this->action(), [4], ['visibility' => '2'], 2);
        $plugin->beforeUpdateAttributes($this->action(), [4], ['visibility' => '1'], 0);
    }

    public function testAWebsiteAddNeverFlushes(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('flush');
        $action = $this->action();

        $this->assertSame($action, $this->plugin($capture)->afterUpdateWebsites($action, $action, [4], [2], 'add'));
    }

    public function testASkippedWebsiteChangeDiscardsAStaleCapture(): void
    {
        $capture = $this->capture();
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->exactly(2))->method('discard')->with('websites');

        $plugin = $this->plugin($capture);
        $plugin->beforeUpdateWebsites($this->action(), [4], [2], 'add');
        $plugin->beforeUpdateWebsites($this->action(), [4], [], 'remove');
    }

    public function testWithCaptureOffNothingIsCapturedAndStaleStateIsDiscarded(): void
    {
        $capture = $this->capture(false);
        $capture->expects($this->never())->method('capture');
        $capture->expects($this->never())->method('storeIdsOfWebsites');
        $discarded = [];
        $capture->expects($this->exactly(2))->method('discard')->willReturnCallback(
            function (string $operation) use (&$discarded): void {
                $discarded[] = $operation;
            }
        );

        $plugin = $this->plugin($capture);
        $plugin->beforeUpdateAttributes($this->action(), [4], ['visibility' => '1'], 2);
        $plugin->beforeUpdateWebsites($this->action(), [4], [2], 'remove');

        $this->assertSame(['attributes', 'websites'], $discarded);
    }

    /**
     * @param bool $active Whether any store view has capture on
     * @return RewriteCapture&\PHPUnit\Framework\MockObject\MockObject
     */
    private function capture(bool $active = true): RewriteCapture
    {
        $capture = $this->createMock(RewriteCapture::class);
        $capture->method('isActiveAnywhere')->willReturn($active);

        return $capture;
    }

    /**
     * @param RewriteCapture $capture
     * @return ProductActionPlugin
     */
    private function plugin(RewriteCapture $capture): ProductActionPlugin
    {
        return new ProductActionPlugin($capture);
    }

    /**
     * @return Action
     */
    private function action(): Action
    {
        return $this->createStub(Action::class);
    }
}

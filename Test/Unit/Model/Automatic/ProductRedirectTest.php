<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Model\Automatic\CategoryChooser;
use MageOS\Redirect\Model\Automatic\Fallback;
use MageOS\Redirect\Model\Automatic\ProductRedirect;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\MatchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Option B (PLAN-I §6.8; AC-21, AC-27, AC-28): a disabled product's own URL goes to its category.
 */
class ProductRedirectTest extends TestCase
{
    public function testSwitchedOffCostsNothing(): void
    {
        $config = $this->config(false);
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->never())->method('findOneByData');
        $resource = $this->createMock(ProductResource::class);
        $resource->expects($this->never())->method('getAttributeRawValue');

        $this->assertNull((new ProductRedirect(
            $config,
            $finder,
            $resource,
            $this->createStub(CategoryChooser::class),
            $this->createStub(Fallback::class)
        ))->resolve('disabled.html', 1));
    }

    public function testADisabledProductsOwnUrlRedirectsToTheChosenCategory(): void
    {
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->once())->method('choose')
            ->with($this->identicalTo(42), $this->identicalTo(1), $this->identicalTo(null))
            ->willReturn(['category_id' => 9, 'request_path' => 'women/tops.html']);

        $result = $this->redirect($this->rewrite(), '2', $chooser)->resolve('disabled.html', 1);

        $this->assertInstanceOf(MatchResultInterface::class, $result);
        $this->assertNull($result->getRedirectId());
        $this->assertSame('not_found', $result->getStage());
        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame('women/tops.html', $result->getLocation());
        $this->assertTrue($result->isAutomatic());
    }

    public function testAnInvalidConfiguredTypeLeavesThePlainNotFound(): void
    {
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->never())->method('choose');

        $this->assertNull($this->redirect($this->rewrite(), '2', $chooser, null, null)->resolve('disabled.html', 1));
    }

    public function testA410TypeAnswersGoneThroughTheFallbackWithoutLookingForACategory(): void
    {
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->never())->method('choose');
        $gone     = new MatchResult(null, 'not_found', 410, null, true);
        $fallback = $this->createMock(Fallback::class);
        $fallback->expects($this->once())->method('answer')->with(1, null, 410)->willReturn($gone);

        $redirect = $this->redirect($this->rewrite(), '2', $chooser, $fallback, 410);

        $this->assertSame($gone, $redirect->resolve('d.html', 1));
    }

    public function testTheStatusIsReadAtTheStoreViewAskedAbout(): void
    {
        $resource = $this->createMock(ProductResource::class);
        $resource->expects($this->once())->method('getAttributeRawValue')
            ->with($this->identicalTo(42), 'status', $this->identicalTo(3))
            ->willReturn('1');

        $this->assertNull((new ProductRedirect(
            $this->config(true),
            $this->finder($this->rewrite()),
            $resource,
            $this->createStub(CategoryChooser::class),
            $this->createStub(Fallback::class)
        ))->resolve('disabled.html', 3));
    }

    /**
     * @dataProvider statusesThatAreNotDisabled
     * @param mixed $status
     */
    #[DataProvider('statusesThatAreNotDisabled')]
    public function testAProductThatIsNotDisabledIsLeftAlone(mixed $status): void
    {
        $this->assertNull($this->redirect($this->rewrite(), $status)->resolve('p.html', 1));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function statusesThatAreNotDisabled(): array
    {
        return ['enabled' => ['1'], 'no value' => [false], 'null' => [null]];
    }

    public function testNoRewriteIsNotAProduct(): void
    {
        $this->assertNull($this->redirect(null, '2')->resolve('p.html', 1));
    }

    /**
     * @dataProvider rewritesThatAreNotAnOwnProductUrl
     * @param string $type
     * @param int $redirectType
     */
    #[DataProvider('rewritesThatAreNotAnOwnProductUrl')]
    public function testOnlyAProductsNonRedirectingRewriteCounts(string $type, int $redirectType): void
    {
        $rewrite = $this->createStub(UrlRewrite::class);
        $rewrite->method('getEntityType')->willReturn($type);
        $rewrite->method('getRedirectType')->willReturn($redirectType);
        $rewrite->method('getEntityId')->willReturn(42);
        $rewrite->method('getMetadata')->willReturn([]);

        $this->assertNull($this->redirect($rewrite, '2')->resolve('p.html', 1));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function rewritesThatAreNotAnOwnProductUrl(): array
    {
        return [
            'a category'        => ['category', 0],
            'a CMS page'        => ['cms-page', 0],
            'a 301 history row' => ['product', 301],
        ];
    }

    public function testACategoryPathUrlPassesItsCategoryToTheChooser(): void
    {
        $chooser = $this->createMock(CategoryChooser::class);
        $chooser->expects($this->once())->method('choose')
            ->with($this->identicalTo(42), $this->identicalTo(1), $this->identicalTo(17))
            ->willReturn(['category_id' => 17, 'request_path' => 'shoes.html']);

        $result = $this->redirect($this->rewrite(['category_id' => '17']), '2', $chooser)->resolve('shoes/p.html', 1);

        $this->assertSame('shoes.html', $result?->getLocation());
    }

    public function testWithNoCategoryTheFallbackAnswersWithoutARule(): void
    {
        $chooser = $this->createStub(CategoryChooser::class);
        $chooser->method('choose')->willReturn(null);
        $fallback = $this->createMock(Fallback::class);
        $answer   = new MatchResult(null, 'not_found', 410, null, true);
        $fallback->expects($this->once())->method('answer')->with(1, null, 302)->willReturn($answer);

        $result = $this->redirect($this->rewrite(), '2', $chooser, $fallback)->resolve('p.html', 1);

        $this->assertSame($answer, $result);
    }

    public function testTheRewriteIsLookedUpByPathInTheStoreView(): void
    {
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->once())->method('findOneByData')
            ->with(['request_path' => 'a/b.html', 'store_id' => 4])->willReturn(null);

        $this->assertNull((new ProductRedirect(
            $this->config(true),
            $finder,
            $this->createStub(ProductResource::class),
            $this->createStub(CategoryChooser::class),
            $this->createStub(Fallback::class)
        ))->resolve('a/b.html', 4));
    }

    /**
     * @param UrlRewrite|null $rewrite
     * @param mixed $status
     * @param CategoryChooser|null $chooser
     * @param Fallback|null $fallback
     * @return ProductRedirect
     */
    private function redirect(
        ?UrlRewrite $rewrite,
        mixed $status,
        ?CategoryChooser $chooser = null,
        ?Fallback $fallback = null,
        ?int $type = 302
    ): ProductRedirect {
        $resource = $this->createStub(ProductResource::class);
        $resource->method('getAttributeRawValue')->willReturn($status);
        $chooser ??= $this->createStub(CategoryChooser::class);

        return new ProductRedirect(
            $this->config(true, $type),
            $this->finder($rewrite),
            $resource,
            $chooser,
            $fallback ?? $this->createStub(Fallback::class)
        );
    }

    /**
     * @param UrlRewrite|null $rewrite
     * @return UrlFinderInterface
     */
    private function finder(?UrlRewrite $rewrite): UrlFinderInterface
    {
        $finder = $this->createStub(UrlFinderInterface::class);
        $finder->method('findOneByData')->willReturn($rewrite);

        return $finder;
    }

    /**
     * @param array<string, string> $metadata
     * @return UrlRewrite
     */
    private function rewrite(array $metadata = []): UrlRewrite
    {
        $rewrite = $this->createStub(UrlRewrite::class);
        $rewrite->method('getEntityType')->willReturn('product');
        // As the database answers: numeric strings.
        $rewrite->method('getRedirectType')->willReturn('0');
        $rewrite->method('getEntityId')->willReturn('42');
        $rewrite->method('getMetadata')->willReturn($metadata);

        return $rewrite;
    }

    /**
     * @param bool $enabled
     * @param int|null $type The automatic redirect type; null as for an invalid stored value
     * @return Config
     */
    private function config(bool $enabled, ?int $type = 302): Config
    {
        $config = $this->createStub(Config::class);
        $config->method('isDisabledProductRedirectEnabled')->willReturn($enabled);
        $config->method('getAutomaticRedirectType')->willReturn($type);

        return $config;
    }
}

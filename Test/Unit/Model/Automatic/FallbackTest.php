<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Automatic\Fallback;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The four fallbacks (PLAN-I §6.8; AC-26): home, 410, 404 and a custom URL.
 */
class FallbackTest extends TestCase
{
    public function testHomeIsTheStoresBaseUrlWithTheGivenStatusAndRule(): void
    {
        $result = $this->fallback(Config::FALLBACK_HOME)->answer(1, 7, 308);

        $this->assertSame('/', $result?->getLocation());
        $this->assertSame(308, $result->getStatusCode());
        $this->assertSame(7, $result->getRedirectId());
        $this->assertSame(RedirectMatcherInterface::STAGE_NOT_FOUND, $result->getStage());
        $this->assertTrue($result->isAutomatic());
    }

    public function testGoneAnswers410WithNoLocation(): void
    {
        $result = $this->fallback(Config::FALLBACK_GONE)->answer(1, null, 301);

        $this->assertSame(410, $result?->getStatusCode());
        $this->assertNull($result->getLocation());
        $this->assertNull($result->getRedirectId());
        $this->assertTrue($result->isAutomatic());
    }

    public function testNotFoundAnswersNothing(): void
    {
        $this->assertNull($this->fallback(Config::FALLBACK_NOT_FOUND)->answer(1, 7, 301));
    }

    public function testACustomUrlIsTheLocation(): void
    {
        $result = $this->fallback(Config::FALLBACK_URL, 'sale')->answer(1, 7, 302);

        $this->assertSame('sale', $result?->getLocation());
        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame(7, $result->getRedirectId());
    }

    public function testAnEmptyCustomUrlAnswersNothing(): void
    {
        $this->assertNull($this->fallback(Config::FALLBACK_URL, '')->answer(1, 7, 301));
    }

    /**
     * The fallback is read for the store view asked about.
     *
     * @dataProvider storeViews
     * @param int $storeId
     */
    #[DataProvider('storeViews')]
    public function testTheFallbackIsReadPerStoreView(int $storeId): void
    {
        $config = $this->createMock(Config::class);
        $config->expects($this->once())->method('getFallback')->with($storeId)->willReturn(Config::FALLBACK_GONE);

        $this->assertSame(
            410,
            (new Fallback($config, $this->createStub(StoreRootCategory::class)))
                ->answer($storeId, null, 301)?->getStatusCode()
        );
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function storeViews(): array
    {
        return ['store 1' => [1], 'store 5' => [5]];
    }

    /**
     * @param string $fallback
     * @param string $url
     * @return Fallback
     */
    private function fallback(string $fallback, string $url = ''): Fallback
    {
        $config = $this->createStub(Config::class);
        $config->method('getFallback')->willReturn($fallback);
        $config->method('getFallbackUrl')->willReturn($url);

        return new Fallback($config, $this->createStub(StoreRootCategory::class));
    }

    /**
     * A 410 automatic status code answers "410 Gone" with no location, whatever the fallback says.
     *
     * @dataProvider everyFallback
     * @param string $fallback
     */
    #[DataProvider('everyFallback')]
    public function testA410StatusCodeAnswersGoneWhateverTheFallback(string $fallback): void
    {
        $result = $this->fallback($fallback, 'sale')->answer(1, 7, 410);

        $this->assertSame(410, $result?->getStatusCode());
        $this->assertNull($result->getLocation());
        $this->assertSame(7, $result->getRedirectId());
        $this->assertTrue($result->isAutomatic());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function everyFallback(): array
    {
        return [
            'home'      => [Config::FALLBACK_HOME],
            'gone'      => [Config::FALLBACK_GONE],
            'not found' => [Config::FALLBACK_NOT_FOUND],
            'url'       => [Config::FALLBACK_URL],
        ];
    }

    /**
     * @dataProvider rootCategoryCases
     * @param int $categoryId
     * @param bool $expected
     */
    #[DataProvider('rootCategoryCases')]
    public function testOnlyTheStoreViewsRootCategoryIsTheRoot(int $categoryId, bool $expected): void
    {
        $root = $this->createMock(StoreRootCategory::class);
        $root->expects($this->once())->method('idFor')->with(1)->willReturn(2);
        // A store with a root category of its own: category 0 doesn't apply there.
        $root->method('resolveTarget')->willReturnCallback(
            static fn (int $id): ?int => $id === 0 ? null : $id
        );

        $fallback = new Fallback($this->createStub(Config::class), $root);

        $this->assertSame($expected, $fallback->isStoreRoot($categoryId, 1));
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function rootCategoryCases(): array
    {
        return ['the root' => [2, true], 'another category' => [12, false], 'no category' => [0, false]];
    }

    public function testCategoryZeroIsTheRootOfAStoreWhoseRootIsZero(): void
    {
        $root = $this->createStub(StoreRootCategory::class);
        $root->method('idFor')->willReturn(1);
        $root->method('resolveTarget')->willReturn(1);

        $this->assertTrue((new Fallback($this->createStub(Config::class), $root))->isStoreRoot(0, 1));
    }
}

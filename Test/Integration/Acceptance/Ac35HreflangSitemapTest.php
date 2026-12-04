<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\SeoTestCase;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;
use MageOS\Seo\Model\ResourceModel\UrlRewrite as UrlRewriteResource;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-35, hreflang in the sitemap, and in Seo's fetcher itself: an always-apply rule over
 * one store view's URL takes that store view out of the default store view's alternates; with no
 * rules the alternates are all there.
 *
 * Three store views (the default en-US, `german` de-DE, `french` fr-FR, each on its own host), as in
 * Ac35HreflangHeadTest. The default store view's real sitemap is generated through Seo's generator;
 * without a rule each row lists every store view at the URL that store view serves the entity at
 * (read from the URL rewrites, independent of the sitemap), and with a rule over the German URL for
 * the German store view the German alternates are gone and the rest are as before. The four methods
 * of Seo's `UrlRewriteFetcher` are also asked directly and compared with Seo's own, unplugged.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac35HreflangSitemapTest extends SeoTestCase
{
    /**
     * What is listed: product, category or a CMS page.
     *
     * @return array<string, array{0: string}>
     */
    public static function kinds(): array
    {
        return [
            'product'  => ['product'],
            'category' => ['category'],
            'CMS page' => ['cms-page'],
        ];
    }

    /**
     * @dataProvider kinds
     * @param string $kind
     * @return void
     */
    #[DataProvider('kinds')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testWithNoRulesTheRowListsEveryStoreView(string $kind): void
    {
        $this->selectSeoGenerator();
        $this->threeLanguages();
        $id   = $this->entityId($kind);
        $path = $this->entityPath($kind, $id, $this->defaultStoreId());

        $alternates = $this->alternatesOf($path);

        $this->assertSame(['de', 'de-DE', 'en', 'en-US', 'fr', 'fr-FR'], $this->sortedKeys($alternates));
        $this->assertAlternateOn($kind, $id, 'german', $alternates['de-DE']);
        $this->assertAlternateOn($kind, $id, 'french', $alternates['fr-FR']);
    }

    /**
     * @dataProvider kinds
     * @param string $kind
     * @return void
     */
    #[DataProvider('kinds')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testARuleOverAStoreViewsUrlTakesThatStoreViewOutOfTheRow(string $kind): void
    {
        $this->selectSeoGenerator();
        $this->threeLanguages();
        $id   = $this->entityId($kind);
        $path = $this->entityPath($kind, $id, $this->defaultStoreId());
        $this->rule([
            'request_path' => $this->entityPath($kind, $id, $this->storeIdOf('german')),
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$this->storeIdOf('german')],
        ]);

        $alternates = $this->alternatesOf($path);

        $this->assertSame(['en', 'en-US', 'fr', 'fr-FR'], $this->sortedKeys($alternates));
        $this->assertAlternateOn($kind, $id, 'french', $alternates['fr-FR'], 'French is untouched.');
    }

    /**
     * Seo's four fetcher methods, asked for the entities of the test: with a rule over the German
     * URL for the German store view, the German entry is gone and the rest are Seo's own; without
     * one the whole result is Seo's own.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testEveryFetcherMethodDropsTheRedirectedStoreViewsEntry(): void
    {
        $this->threeLanguages();
        $productId = $this->fixtureId('product');
        $page      = $this->cmsPage($this->prefix . 'grouped');
        $group     = 'ac35-' . uniqid();
        Bootstrap::getObjectManager()->get(\MageOS\Seo\Model\Cms\ConfigRepository::class)
            ->save((int) $page->getId(), ['hreflang_group' => $group]);
        $german = $this->storeIdOf('german');
        $calls  = [
            'fetchForEntity'    => static fn (UrlRewriteFetcher $f): array
                => $f->fetchForEntity('product', $productId),
            'fetchForEntities'  => static fn (UrlRewriteFetcher $f): array
                => $f->fetchForEntities('product', [$productId])[$productId] ?? [],
            'fetchForCmsGroup'  => static fn (UrlRewriteFetcher $f): array
                => $f->fetchForCmsGroup($group),
            'fetchForCmsGroups' => static fn (UrlRewriteFetcher $f): array
                => $f->fetchForCmsGroups([$group])[$group] ?? [],
        ];
        $seoAlone = new UrlRewriteFetcher(Bootstrap::getObjectManager()->get(UrlRewriteResource::class));
        $plugged  = Bootstrap::getObjectManager()->get(UrlRewriteFetcher::class);

        foreach ($calls as $method => $call) {
            $this->assertArrayHasKey($german, $call($seoAlone), "{$method}: Seo alone lists the German store view.");
            $this->assertSame($call($seoAlone), $call($plugged), "{$method}: with no rules, Seo's own result.");
        }

        $this->rule([
            'request_path' => $this->entityPath('product', $productId, $german),
            'target_path'  => $this->prefix . 'target-product',
            'store_ids'    => [$german],
        ]);
        $this->rule([
            'request_path' => $this->entityPath('cms-page', (int) $page->getId(), $german),
            'target_path'  => $this->prefix . 'target-page',
            'store_ids'    => [$german],
        ]);
        foreach ($calls as $method => $call) {
            $expected = $call($seoAlone);
            unset($expected[$german]);
            $this->assertSame($expected, $call($plugged), "{$method}: only the German entry is dropped.");
        }
    }

    /**
     * The default store view's sitemap alternates of the row at a path.
     *
     * @param string $path
     * @return array<string,string> hreflang => href
     */
    private function alternatesOf(string $path): array
    {
        $rows = $this->alternatesByLoc($this->generateFor($this->defaultStoreId()));
        foreach ($rows as $loc => $alternates) {
            if (str_ends_with($loc, '/' . $path)) {
                return $alternates;
            }
        }
        $this->fail('The sitemap has no row for ' . $path . '; it lists ' . implode(', ', array_keys($rows)));
    }

    /**
     * The fixture entity's ID, or a new CMS page's (created after the store views).
     *
     * @param string $kind
     * @return int
     */
    private function entityId(string $kind): int
    {
        return match ($kind) {
            'product'  => $this->fixtureId('product'),
            'category' => $this->categoryId(),
            default    => (int) $this->cmsPage($this->prefix . 'page')->getId(),
        };
    }

    /**
     * The fixture category, with its URL rewrites in every store view.
     *
     * @return int
     */
    private function categoryId(): int
    {
        $id = $this->fixtureId('category');
        $this->ensureCategoryRewrites($id);

        return $id;
    }

    /**
     * The codes, sorted.
     *
     * @param array<string,string> $alternates
     * @return string[]
     */
    private function sortedKeys(array $alternates): array
    {
        $keys = array_keys($alternates);
        sort($keys);

        return $keys;
    }
}

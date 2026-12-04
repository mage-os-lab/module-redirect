<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\SeoTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-31, the sitemap: with "MageOS SEO" as the store view's generator, an always-apply
 * rule over a live product, category or CMS page URL leaves it out of that store view's sitemap; a
 * 404-only rule, an automatic rule, an inactive rule and the module switched off leave it
 * unchanged; a rule for another store view leaves the file unchanged.
 *
 * Real sitemaps, generated through Seo's own generator (core's `Sitemap::generateXml()` under the
 * store view's frontend) and read back. Each test generates a baseline first, so "left out" is
 * always against a file that listed the URL. Rules are committed, so their change events run as for
 * a merchant; the "Redirect Rules" cache type is on, as in production.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac31SitemapTest extends SeoTestCase
{
    /**
     * The three kinds of live URL, and the scopes and shapes a rule over one can take.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function redirectedUrls(): array
    {
        return [
            'product, own store view'     => ['product', 'own', false],
            'category, own store view'    => ['category', 'own', false],
            'CMS page, own store view'    => ['cms-page', 'own', false],
            'product, all store views'    => ['product', 'all', false],
            'product, by a wildcard rule' => ['product', 'own', true],
        ];
    }

    /**
     * @dataProvider redirectedUrls
     * @param string $kind product, category or cms-page
     * @param string $scope `own` (the store view's ID) or `all` (store 0)
     * @param bool $wildcard Whether the rule is a pattern matching the URL
     * @return void
     */
    #[DataProvider('redirectedUrls')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, ['category_ids' => ['$category.id$']], as: 'product')]
    public function testAnAlwaysApplyRuleLeavesALiveUrlOutOfTheSitemap(
        string $kind,
        string $scope,
        bool $wildcard
    ): void {
        $this->selectSeoGenerator();
        $storeId = $this->defaultStoreId();
        $paths   = $this->livePaths($storeId);

        $before = $this->locs($this->generateFor($storeId, '_1'));
        foreach ($paths as $name => $path) {
            $this->assertCount(1, $this->locsOf($before, $path), "Baseline: the {$name} is listed.");
        }

        $this->rule([
            'request_path' => $wildcard ? substr($paths[$kind], 0, -2) . '*' : $paths[$kind],
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$scope === 'all' ? 0 : $storeId],
        ]);
        $after = $this->locs($this->generateFor($storeId, '_2'));

        $this->assertSame([], $this->locsOf($after, $paths[$kind]), "The redirected {$kind} is left out.");
        $this->assertSame(
            array_values(array_diff($before, $this->locsOf($before, $paths[$kind]))),
            $after,
            'Nothing else changed.'
        );
    }

    /**
     * Rules that never fire on a live page.
     *
     * @return array<string, array{0: string}>
     */
    public static function rulesThatLeaveTheSitemapAlone(): array
    {
        return [
            '404-only rule'       => ['not-found-only'],
            'automatic rule'      => ['automatic'],
            'inactive rule'       => ['inactive'],
            'module switched off' => ['switched-off'],
        ];
    }

    /**
     * @dataProvider rulesThatLeaveTheSitemapAlone
     * @param string $case
     * @return void
     */
    #[DataProvider('rulesThatLeaveTheSitemapAlone')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, ['category_ids' => ['$category.id$']], as: 'product')]
    public function testARuleThatNeverFiresOnALivePageLeavesTheSitemapUnchanged(string $case): void
    {
        $this->selectSeoGenerator();
        $storeId = $this->defaultStoreId();
        $paths   = $this->livePaths($storeId);
        $before  = $this->locs($this->generateFor($storeId, '_1'));
        $this->assertCount(1, $this->locsOf($before, $paths['product']), 'Baseline: the product is listed.');

        $data = [
            'request_path' => $paths['product'],
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$storeId],
        ];
        switch ($case) {
            case 'not-found-only':
                $data['not_found_only'] = true;
                break;
            case 'automatic':
                // Automatic rules are made for the 404 stage (PLAN-I §6.10).
                $data['source']         = RedirectInterface::SOURCE_AUTO;
                $data['not_found_only'] = true;
                break;
            case 'inactive':
                $data['is_active'] = false;
                break;
            case 'switched-off':
                $this->setRedirectsEnabled('default', false);
                break;
        }
        $this->rule($data);

        $this->assertSame($before, $this->locs($this->generateFor($storeId, '_2')));
    }

    /**
     * A rule for another store view says nothing about this one's URLs, though the path is the same.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'other')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, ['category_ids' => ['$category.id$']], as: 'product')]
    public function testARuleForAnotherStoreViewLeavesThisStoreViewsFileUnchanged(): void
    {
        $this->selectSeoGenerator();
        $storeId = $this->defaultStoreId();
        $paths   = $this->livePaths($storeId);
        $before  = $this->locs($this->generateFor($storeId, '_1'));
        $this->assertCount(1, $this->locsOf($before, $paths['product']), 'Baseline: the product is listed.');

        foreach ($paths as $path) {
            $this->rule([
                'request_path' => $path,
                'target_path'  => $this->prefix . 'target',
                'store_ids'    => [$this->storeIdOf('other')],
            ]);
        }

        $this->assertSame($before, $this->locs($this->generateFor($storeId, '_2')));
    }

    /**
     * The live paths of the fixture product and category and of a new CMS page in a store view.
     *
     * @param int $storeId
     * @return array<string, string> product, category and cms-page => request path
     */
    private function livePaths(int $storeId): array
    {
        $page = $this->cmsPage($this->prefix . 'page');

        return [
            'product'  => $this->entityPath('product', $this->fixtureId('product'), $storeId),
            'category' => $this->entityPath('category', $this->fixtureId('category'), $storeId),
            'cms-page' => $this->entityPath('cms-page', (int) $page->getId(), $storeId),
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Cache;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Test\Integration\Model\Http\SavesRules;
use PHPUnit\Framework\TestCase;

/**
 * Saving an always-apply rule over a URL purges the page cached there, so the next request
 * redirects instead of being answered from the page cache — and purges no other page.
 *
 * The cached pages are seeded under the tag a product page carries (`cat_p_<id>`), and the purge
 * is the one the built-in page cache performs on `clean_cache_by_tags` (as MageOS_Seo's
 * SeoPagePurgeTest does). The product is a fixture: CI's catalogue is empty.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation disabled
 * @magentoAppIsolation enabled
 * @magentoCache full_page enabled
 */
class PagePurgeTest extends TestCase
{
    use SavesRules;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->cleanRuleCache();
        $this->pageCache()->clean();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteSavedRules();
        $this->pageCache()->clean();
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    #[DataFixture(ProductFixture::class, as: 'other')]
    public function testAnAlwaysApplyRuleOverAProductUrlPurgesThatProductsPagesOnly(): void
    {
        [$product, $other] = $this->ids('product', 'other');
        $this->seed(['product' => 'cat_p_' . $product, 'other' => 'cat_p_' . $other]);

        $this->saveRule($this->productPath($product), 301, false, 'mageos-redirect-b3-elsewhere', [
            $this->defaultStoreId(),
        ]);

        $this->assertPurged('product');
        $this->assertCached('other');
    }

    /**
     * A pattern purges the pages under its literal prefix.
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    #[DataFixture(ProductFixture::class, as: 'other')]
    public function testAnAlwaysApplyPatternPurgesThePagesUnderItsPrefix(): void
    {
        [$product, $other] = $this->ids('product', 'other');
        $this->seed(['product' => 'cat_p_' . $product, 'other' => 'cat_p_' . $other]);
        $path = $this->productPath($product);

        // The product's path up to its last character, then `*`: it covers the product and not the
        // other fixture, whose URL key differs.
        $this->saveRule(substr($path, 0, -1) . '*', 301, false, 'mageos-redirect-b3-elsewhere', [
            $this->defaultStoreId(),
        ]);

        $this->assertPurged('product');
        $this->assertCached('other');
    }

    /**
     * A not-found-only rule never answers a live page, and 404s are never cached (PLAN-I F6), so
     * there is nothing to purge.
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testANotFoundOnlyRulePurgesNothing(): void
    {
        [$product] = $this->ids('product');
        $this->seed(['product' => 'cat_p_' . $product]);

        $this->saveRule($this->productPath($product), 301, true, 'mageos-redirect-b3-elsewhere', [
            $this->defaultStoreId(),
        ]);

        $this->assertCached('product');
    }

    /**
     * The product's own URL in the default store view, as core stored it.
     *
     * @param int $productId
     * @return string
     */
    private function productPath(int $productId): string
    {
        $rewrite = Bootstrap::getObjectManager()->get(UrlFinderInterface::class)->findOneByData([
            UrlRewrite::ENTITY_TYPE   => 'product',
            UrlRewrite::ENTITY_ID     => $productId,
            UrlRewrite::STORE_ID      => $this->defaultStoreId(),
            UrlRewrite::REDIRECT_TYPE => 0,
        ]);
        $this->assertNotNull($rewrite, 'The fixture product has no URL rewrite.');

        return (string) $rewrite->getRequestPath();
    }

    /**
     * IDs of the named fixtures.
     *
     * @param string ...$names
     * @return int[]
     */
    private function ids(string ...$names): array
    {
        $storage = DataFixtureStorageManager::getStorage();

        return array_map(static fn (string $name): int => (int) $storage->get($name)->getId(), $names);
    }

    /**
     * Cache a page under each name, with its tag.
     *
     * @param array<string, string> $pages
     * @return void
     */
    private function seed(array $pages): void
    {
        foreach ($pages as $name => $tag) {
            $this->pageCache()->save('<html>' . $name . '</html>', $this->key($name), [$tag]);
        }
    }

    /**
     * @param string $name
     * @return void
     */
    private function assertCached(string $name): void
    {
        $this->assertSame(
            '<html>' . $name . '</html>',
            $this->pageCache()->load($this->key($name)),
            'The ' . $name . ' page was purged.'
        );
    }

    /**
     * @param string $name
     * @return void
     */
    private function assertPurged(string $name): void
    {
        $this->assertFalse($this->pageCache()->load($this->key($name)), 'The ' . $name . ' page was not purged.');
    }

    /**
     * @param string $name
     * @return string
     */
    private function key(string $name): string
    {
        return 'mageos_redirect_b3_purge_' . $name;
    }

    /**
     * @return FullPageCache
     */
    private function pageCache(): FullPageCache
    {
        return Bootstrap::getObjectManager()->get(FullPageCache::class);
    }
}

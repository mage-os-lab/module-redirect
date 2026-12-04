<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Performance;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\QueryLog;
use MageOS\Redirect\Test\Integration\Fixture\SeoTestCase;
use MageOS\Seo\Api\Sitemap\ItemEnricherInterface;
use MageOS\Seo\Api\Sitemap\ItemFilterInterface;
use MageOS\Seo\Api\Sitemap\SitemapItemInterface;
use MageOS\Seo\Model\Cms\ConfigRepository;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;
use MageOS\Seo\Model\ResourceModel\UrlRewrite as UrlRewriteResource;
use MageOS\Seo\Model\Sitemap\Generator;
use MageOS\Seo\Model\Sitemap\SitemapItem;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-33, cost: a 1,000-item chunk costs one Redirect query when the store view has
 * always-apply rules and none when it has none; the hreflang plugin costs none when no store view in
 * its result has any.
 *
 * Counted through the default connection's profiler (Fixture\QueryLog), as Ac18ScaleTest does, and
 * "warm" the same way: the "Redirect Rules" cache type — disabled in the integration sandbox, so
 * enabled here, or every count would be a cold one — was filled by an earlier call on other paths.
 *
 * The chunk goes through the enricher and the filter registered under the name `mageos_redirect` on
 * Seo's sitemap generator (PLAN-I §6.3), read from the generator's own `enrichers` and `filters`,
 * as the generator calls them: the enricher once for the chunk, the filter for each item.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac33SeoCostTest extends SeoTestCase
{
    private const CHUNK = 1000;

    /**
     * A chunk in a store view with always-apply rules, exact and wildcard: one query, whatever the
     * chunk holds, and the redirected items are the ones filtered out.
     *
     * @return void
     */
    public function testAThousandItemChunkCostsOneQueryWhereThereAreAlwaysApplyRules(): void
    {
        $storeId = $this->defaultStoreId();
        $this->rule(['request_path' => $this->prefix . 'item/7', 'target_path' => 'x', 'store_ids' => [$storeId]]);
        $this->rule(['request_path' => $this->prefix . 'wild/*', 'target_path' => 'x', 'store_ids' => [$storeId]]);
        $this->rule(['request_path' => $this->prefix . 'gone', 'target_path' => 'x', 'not_found_only' => true]);
        $this->warm($storeId);

        $items = $this->items(self::CHUNK, $this->prefix . 'item/');
        $items[0] = $this->item($this->prefix . 'wild/deep/er');
        $included = [];
        $queries  = QueryLog::of(function () use ($items, $storeId, &$included): void {
            $included = $this->runChunk($items, $storeId);
        });

        $this->assertCount(1, $queries->onRedirectTables()->all(), 'One Redirect query:' . $queries->describe());
        $this->assertCount(1, $queries->onRedirectTables()->reads(), 'A read of the rules.');
        $this->assertFalse($included[0], 'The wildcard-redirected item is left out.');
        $this->assertFalse($included[7], 'The exactly redirected item is left out.');
        $this->assertCount(self::CHUNK - 2, array_filter($included), 'Every other item stays.');
    }

    /**
     * No active always-apply rule in the store view (a 404-only rule and an inactive rule are not
     * one): nothing is queried, and nothing is filtered out.
     *
     * @return void
     */
    public function testAChunkCostsNothingWhereThereAreNoAlwaysApplyRules(): void
    {
        $storeId = $this->defaultStoreId();
        $this->rule(['request_path' => $this->prefix . 'item/7', 'target_path' => 'x', 'not_found_only' => true]);
        $this->rule(['request_path' => $this->prefix . 'item/8', 'target_path' => 'x', 'is_active' => false]);
        $this->warm($storeId);

        $items    = $this->items(self::CHUNK, $this->prefix . 'item/');
        $included = [];
        $queries  = QueryLog::of(function () use ($items, $storeId, &$included): void {
            $included = $this->runChunk($items, $storeId);
        });

        $this->assertSame([], $queries->onRedirectTables()->all(), 'No Redirect query:' . $queries->describe());
        $this->assertCount(self::CHUNK, array_filter($included), 'Nothing is filtered out.');
    }

    /**
     * Switched off for the store view, a chunk costs nothing even with always-apply rules, cold or warm.
     *
     * @return void
     */
    public function testAChunkCostsNothingWhereTheModuleIsSwitchedOff(): void
    {
        $storeId = $this->defaultStoreId();
        $this->rule(['request_path' => $this->prefix . 'item/7', 'target_path' => 'x', 'store_ids' => [$storeId]]);
        $this->setRedirectsEnabled('default', false);

        $items    = $this->items(self::CHUNK, $this->prefix . 'item/');
        $included = [];
        $queries  = QueryLog::of(function () use ($items, $storeId, &$included): void {
            $included = $this->runChunk($items, $storeId);
        });

        $this->assertSame([], $queries->onRedirectTables()->all(), 'No Redirect query:' . $queries->describe());
        $this->assertCount(self::CHUNK, array_filter($included), 'Nothing is filtered out.');
    }

    /**
     * Seo's four fetcher methods, by name.
     *
     * @return array<string, array{0: string}>
     */
    public static function fetcherMethods(): array
    {
        return [
            'fetchForEntity'     => ['fetchForEntity'],
            'fetchForEntities'   => ['fetchForEntities'],
            'fetchForCmsGroup'   => ['fetchForCmsGroup'],
            'fetchForCmsGroups'  => ['fetchForCmsGroups'],
        ];
    }

    /**
     * Hreflang: no store view in the result has an always-apply rule (only 404-only and inactive
     * rules exist, in the store views the result names), so the plugin queries nothing and the result
     * is what Seo's own fetcher returns.
     *
     * @dataProvider fetcherMethods
     * @param string $method
     * @return void
     */
    #[DataProvider('fetcherMethods')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testTheHreflangPluginCostsNothingWhereNoStoreViewInTheResultHasRules(string $method): void
    {
        $default = $this->defaultStoreId();
        $german  = $this->storeIdOf('german');
        $path    = $this->prefix . 'any';
        $this->rule([
            'request_path'   => $path,
            'target_path'    => 'x',
            'not_found_only' => true,
            'store_ids'      => [$default],
        ]);
        $this->rule([
            'request_path' => $path . '2',
            'target_path'  => 'x',
            'is_active'    => false,
            'store_ids'    => [$german],
        ]);
        $call = $this->fetcherCall($method);
        $call($this->fetcher());

        $result  = null;
        $queries = QueryLog::of(function () use ($call, &$result): void {
            $result = $call($this->fetcher());
        });

        $this->assertSame([], $queries->onRedirectTables()->all(), 'No Redirect query:' . $queries->describe());
        $this->assertNotEmpty($result, 'The measurement is against a result with store views in it.');
        $this->assertSame($call($this->seoAlone()), $result, 'The result is Seo\'s own.');
    }

    /**
     * The control for the test above: with an always-apply rule in one of the result's store views
     * the counter does see queries and the entry goes. It makes no claim about how many queries per
     * store view: only one store view has a rule here, so a count could not tell one query per
     * store view from one per call.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testTheHreflangPluginQueriesOnlyWhereAStoreViewInTheResultHasRules(): void
    {
        $german = $this->storeIdOf('german');
        $id     = $this->fixtureId('product');
        $this->rule([
            'request_path' => $this->entityPath('product', $id, $german),
            'target_path'  => 'x',
            'store_ids'    => [$german],
        ]);
        $this->fetcher()->fetchForEntity('product', $id);

        $result  = [];
        $queries = QueryLog::of(function () use ($id, &$result): void {
            $result = $this->fetcher()->fetchForEntity('product', $id);
        });

        $stores = \count($this->seoAlone()->fetchForEntity('product', $id));
        $this->assertGreaterThanOrEqual(2, $stores, 'The product is in both store views.');
        $this->assertArrayNotHasKey($german, $result, 'The redirected store view is out of the result.');
        $this->assertGreaterThanOrEqual(1, \count($queries->onRedirectTables()->all()), 'The counter sees a query.');
    }

    /**
     * Run the module's enricher over the chunk and its filter over each item.
     *
     * @param SitemapItemInterface[] $items
     * @param int $storeId
     * @return bool[] Whether each item stays, by position
     */
    private function runChunk(array $items, int $storeId): array
    {
        [$enricher, $filter] = $this->redirectPair();
        $enricher->enrich($items, $storeId);

        $included = [];
        foreach ($items as $position => $item) {
            $included[$position] = $filter->isIncluded($item, $storeId);
        }

        return $included;
    }

    /**
     * Fill the caches with a call on other paths than the measured ones.
     *
     * @param int $storeId
     * @return void
     */
    private function warm(int $storeId): void
    {
        $this->runChunk($this->items(5, $this->prefix . 'warm/'), $storeId);
    }

    /**
     * The module's enricher and filter, as registered on Seo's generator under `mageos_redirect`.
     *
     * Reads the `enrichers` and `filters` private properties of Seo's `Generator` by reflection, so a
     * rename of those constructor arguments in Seo breaks this test, not the module.
     *
     * @return array{0: ItemEnricherInterface, 1: ItemFilterInterface}
     */
    private function redirectPair(): array
    {
        $generator = Bootstrap::getObjectManager()->get(Generator::class);
        $pair      = [];
        foreach (['enrichers', 'filters'] as $argument) {
            $property = new \ReflectionProperty(Generator::class, $argument);
            $members  = $property->getValue($generator);
            $this->assertArrayHasKey(
                'mageos_redirect',
                $members,
                "Seo's generator has no {$argument} item 'mageos_redirect'."
            );
            $pair[] = $members['mageos_redirect'];
        }

        return $pair;
    }

    /**
     * Sitemap items with paths under a prefix.
     *
     * @param int $count
     * @param string $pathPrefix
     * @return SitemapItemInterface[]
     */
    private function items(int $count, string $pathPrefix): array
    {
        $items = [];
        for ($n = 0; $n < $count; $n++) {
            $items[] = $this->item($pathPrefix . $n);
        }

        return $items;
    }

    /**
     * A plain sitemap item for a path.
     *
     * @param string $path
     * @return SitemapItemInterface
     */
    private function item(string $path): SitemapItemInterface
    {
        return new SitemapItem($path, '0.5', 'daily');
    }

    /**
     * Seo's fetcher as the application builds it, plugins included.
     *
     * @return UrlRewriteFetcher
     */
    private function fetcher(): UrlRewriteFetcher
    {
        return Bootstrap::getObjectManager()->get(UrlRewriteFetcher::class);
    }

    /**
     * Seo's fetcher with no plugin on it: what Seo alone returns.
     *
     * @return UrlRewriteFetcher
     */
    private function seoAlone(): UrlRewriteFetcher
    {
        return new UrlRewriteFetcher(Bootstrap::getObjectManager()->get(UrlRewriteResource::class));
    }

    /**
     * One of the four methods, called on the fetcher it is given, with arguments naming the fixture
     * product (and a CMS page in a translation group).
     *
     * @param string $method
     * @return callable
     */
    private function fetcherCall(string $method): callable
    {
        $productId = $this->fixtureId('product');
        $page      = $this->cmsPage($this->prefix . 'grouped');
        $group     = 'ac33-' . uniqid();
        Bootstrap::getObjectManager()->get(ConfigRepository::class)
            ->save((int) $page->getId(), ['hreflang_group' => $group]);
        unset($page);

        return match ($method) {
            'fetchForEntity'    => static fn (UrlRewriteFetcher $f): array => $f->fetchForEntity('product', $productId),
            'fetchForEntities'  => static fn (UrlRewriteFetcher $f): array
                => $f->fetchForEntities('product', [$productId]),
            'fetchForCmsGroup'  => static fn (UrlRewriteFetcher $f): array => $f->fetchForCmsGroup($group),
            default             => static fn (UrlRewriteFetcher $f): array => $f->fetchForCmsGroups([$group]),
        };
    }
}

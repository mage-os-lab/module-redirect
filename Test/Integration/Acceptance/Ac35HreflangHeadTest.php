<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use MageOS\Seo\Model\Config as SeoConfig;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-35, hreflang in the page head: a product, a category and a CMS page with alternates
 * in several store views; an always-apply rule over one store view's URL takes that store view out of
 * the default store view's alternates; with no rules the alternates are all there.
 *
 * Three store views: the default one in en-US, `german` in de-DE and `french` in fr-FR, each on its
 * own host. With two, taking one out would leave a set of one, which Seo never declares, and "left
 * out" could not be told from "nothing rendered". The rule is for the German store view only, and
 * the page rendered is the default store view's.
 *
 * One storefront request per test method. The "Seo alone" side is the test without a rule: every
 * alternate is there, each at the URL its store view serves the entity at (read from the URL
 * rewrites, not from the page), so a rule-less run that differed from Seo's output would fail it.
 * (The same sitemap-side test: Ac35HreflangSitemapTest.)
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac35HreflangHeadTest extends StorefrontTestCase
{
    use EntityUrls;

    private const GERMAN_HOST = 'http://de.localhost/';
    private const FRENCH_HOST = 'http://fr.localhost/';

    /**
     * What is rendered: product, category or a CMS page.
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
     * With no rule every store view is an alternate, at its own URL.
     *
     * @dataProvider kinds
     * @param string $kind
     * @return void
     */
    #[DataProvider('kinds')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testWithNoRulesEveryStoreViewIsAnAlternate(string $kind): void
    {
        [$uri, $id] = $this->target($kind);
        $this->languages();

        $alternates = $this->alternates($this->rendered($uri));

        $this->assertSame(['de', 'de-DE', 'en', 'en-US', 'fr', 'fr-FR'], $this->sortedKeys($alternates));
        $this->assertAlternateOn($kind, $id, 'german', $alternates['de-DE']);
        $this->assertAlternateOn($kind, $id, 'french', $alternates['fr-FR']);
        $this->assertSame($alternates['de-DE'], $alternates['de'], 'The language-only alternate is the German URL.');
    }

    /**
     * An always-apply rule over the German URL, for the German store view: German is no alternate;
     * the others are as without the rule.
     *
     * @dataProvider kinds
     * @param string $kind
     * @return void
     */
    #[DataProvider('kinds')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testARuleOverAStoreViewsUrlTakesThatStoreViewOutOfTheAlternates(string $kind): void
    {
        [$uri, $id] = $this->target($kind);
        $this->languages();
        $this->rule([
            'request_path' => $this->entityPath($kind, $id, $this->storeId('german')),
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$this->storeId('german')],
        ]);

        $alternates = $this->alternates($this->rendered($uri));

        $this->assertSame(['en', 'en-US', 'fr', 'fr-FR'], $this->sortedKeys($alternates));
        $this->assertAlternateOn($kind, $id, 'french', $alternates['fr-FR'], 'French is untouched.');
        $this->assertStringNotContainsString(self::GERMAN_HOST, implode(' ', $alternates), 'No German URL is left.');
    }

    /**
     * Rules that do not redirect the German URL leave the alternates as they were: a 404-only rule
     * and an inactive one.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function rulesThatChangeNothing(): array
    {
        return [
            '404-only rule' => [['not_found_only' => true]],
            'inactive rule' => [['is_active' => false]],
        ];
    }

    /**
     * @dataProvider rulesThatChangeNothing
     * @param array<string, mixed> $overrides
     * @return void
     */
    #[DataProvider('rulesThatChangeNothing')]
    #[DataFixture(StoreFixture::class, as: 'german')]
    #[DataFixture(StoreFixture::class, as: 'french')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testARuleThatDoesNotRedirectTheStoreViewsUrlChangesNothing(array $overrides): void
    {
        [$uri, $id] = $this->target('product');
        $this->languages();
        $this->rule($overrides + [
            'request_path' => $this->entityPath('product', $id, $this->storeId('german')),
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$this->storeId('german')],
        ]);

        $alternates = $this->alternates($this->rendered($uri));

        $this->assertSame(['de', 'de-DE', 'en', 'en-US', 'fr', 'fr-FR'], $this->sortedKeys($alternates));
    }

    /**
     * The URI of the entity's page and its ID.
     *
     * @param string $kind
     * @return array{0: string, 1: int}
     */
    private function target(string $kind): array
    {
        $storage = DataFixtureStorageManager::getStorage();

        return match ($kind) {
            'product'  => [
                'catalog/product/view/id/' . $storage->get('product')->getId(),
                (int) $storage->get('product')->getId(),
            ],
            'category' => $this->categoryTarget(),
            default    => $this->cmsTarget(),
        };
    }

    /**
     * The fixture category, with its URL rewrites in every store view.
     *
     * @return array{0: string, 1: int}
     */
    private function categoryTarget(): array
    {
        $id = (int) DataFixtureStorageManager::getStorage()->get('category')->getId();
        $this->ensureCategoryRewrites($id);

        return ['catalog/category/view/id/' . $id, $id];
    }

    /**
     * A CMS page for all store views, created after the store views, so each has its URL rewrite.
     *
     * @return array{0: string, 1: int}
     */
    private function cmsTarget(): array
    {
        $page = $this->cmsPage($this->prefix . 'page');

        return ['cms/page/view/page_id/' . $page->getId(), (int) $page->getId()];
    }

    /**
     * Give the fixture store views a language and a host each.
     *
     * @return void
     */
    private function languages(): void
    {
        $languages = ['german' => ['de-DE', self::GERMAN_HOST], 'french' => ['fr-FR', self::FRENCH_HOST]];
        foreach ($languages as $fixture => [$code, $host]) {
            $config    = Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class);
            $storeCode = (string) DataFixtureStorageManager::getStorage()->get($fixture)->getCode();
            $config->setValue(SeoConfig::XML_HREFLANG_CODES, $code, 'store', $storeCode);
            $config->setValue('web/unsecure/base_url', $host, 'store', $storeCode);
            $config->setValue('web/unsecure/base_link_url', $host, 'store', $storeCode);
        }
    }

    /**
     * @param string $fixture
     * @return int
     */
    private function storeId(string $fixture): int
    {
        return (int) DataFixtureStorageManager::getStorage()->get($fixture)->getId();
    }

    /**
     * Assert that an alternate is the entity's URL in a fixture store view, on that store view's host.
     *
     * @param string $kind
     * @param int $id
     * @param string $fixture
     * @param string $url
     * @param string $message
     * @return void
     */
    private function assertAlternateOn(string $kind, int $id, string $fixture, string $url, string $message = ''): void
    {
        $host = $fixture === 'german' ? self::GERMAN_HOST : self::FRENCH_HOST;
        $this->assertUrlOn($host, $this->entityPath($kind, $id, $this->storeId($fixture)), $url, $message);
    }

    /**
     * Dispatch the URI (the one request of the test) and return the page.
     *
     * @param string $uri
     * @return string
     */
    private function rendered(string $uri): string
    {
        $response = $this->send($uri);
        $body     = (string) $response->getBody();
        $this->assertSame(200, $response->getHttpResponseCode(), $uri . ' did not render.');
        $this->assertStringContainsString('</head>', $body, $uri . ' rendered no page.');

        return $body;
    }

    /**
     * The head's alternates, hreflang => href.
     *
     * Any whitespace between the attributes: core 2.4.7 renders a page asset's tag as
     * `<link  rel="alternate" …` (two spaces); 2.4.9 collapses them to one.
     *
     * @param string $body
     * @return array<string,string>
     */
    private function alternates(string $body): array
    {
        preg_match_all('#<link\s+rel="alternate"\s+hreflang="([^"]+)"\s+href="([^"]+)"\s*/>#', $body, $links);

        return array_combine($links[1], array_map('html_entity_decode', $links[2]));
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

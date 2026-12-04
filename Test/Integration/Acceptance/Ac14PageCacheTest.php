<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\Http;
use Magento\Framework\App\PageCache\Kernel;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-14, the page cache: with FPC on, a product page cached, then an always-apply rule
 * saved over its URL → the next request redirects. (L)
 *
 * §6.5: a redirect is never cached, so the one thing to purge is a cached 200 under a new
 * always-apply rule; the purge goes out by the product's cache tag on clean_cache_by_tags, from the
 * change event of the committed save. Without it the cached page answers before any router runs.
 *
 * The built-in page cache runs here as on a storefront: a page is stored by the result plugin and
 * served by the front controller plugin. A page served from the cache is a response of its own, which
 * Http::launch() returns but never writes into the shared response AbstractController::getResponse()
 * reads (MageOS_Seo's SeoCacheTagsOutputTest notes the same); so these requests call launch() as
 * AbstractController::dispatch() does and keep what it returns. The request's URI is set for the
 * cache key, as core's GraphQlCache tests do. The page cache is cleaned before each test (the base
 * class). The cached page is stored through the page cache kernel without a request, and the one
 * request of each test follows the rule's save.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 */
class Ac14PageCacheTest extends StorefrontTestCase
{
    use EntityUrls;

    /**
     * @dataProvider storeScopes
     * @param bool $allStoreViews
     * @return void
     */
    #[DataProvider('storeScopes')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testAnExactRuleSavedOverACachedProductPageRedirectsTheNextRequest(bool $allStoreViews): void
    {
        $path = $this->productPath('product');
        $this->cacheThePage($path, $this->fixtureId('product'));

        $this->rule([
            'request_path' => $path,
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$allStoreViews ? 0 : $this->currentStoreId()],
        ]);

        $this->assertRedirectsTo($this->launch($path), 301, $this->baseLinkUrl() . $this->prefix . 'target');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function storeScopes(): array
    {
        return ['for all store views' => [true], 'for the store view' => [false]];
    }

    /**
     * A wildcard whose literal part is the start of the product's URL purges the page too (§6.5:
     * url_rewrite on literal_prefix%).
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testAWildcardRuleSavedOverACachedProductPageRedirectsTheNextRequest(): void
    {
        $path = $this->productPath('product');
        $this->cacheThePage($path, $this->fixtureId('product'));

        $this->rule([
            'request_path' => substr($path, 0, max(1, \strlen($path) - 3)) . '*',
            'target_path'  => $this->prefix . 'target',
        ]);

        $this->assertRedirectsTo($this->launch($path), 301, $this->baseLinkUrl() . $this->prefix . 'target');
    }

    /**
     * A not-found-only rule over the cached page changes nothing: the page exists (§6.5, F6).
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testANotFoundOnlyRuleLeavesTheCachedPageServed(): void
    {
        $path = $this->productPath('product');
        $this->cacheThePage($path, $this->fixtureId('product'));

        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'target', 'not_found_only' => true]);

        $response = $this->launch($path);
        $this->assertNotRedirected($response, 200);
    }

    /**
     * Put the product page in the page cache, without a request.
     *
     * One test method makes one request, so the cached 200 is stored the way the page cache's own
     * kernel stores a response (Kernel::process(), the call the result plugin makes after a render): a
     * public 200 for the path, tagged with the product's cache tag, as a rendered product page is.
     * Then the kernel's load(), as the front controller plugin calls it, is asked to serve it.
     *
     * @param string $path
     * @param int $productId
     * @return void
     */
    private function cacheThePage(string $path, int $productId): void
    {
        $this->pointRequestAt($path);
        $page = $this->_objectManager->create(HttpResponse::class);
        $page->setHttpResponseCode(200);
        $page->setBody('cached product page');
        $page->setHeader('Cache-Control', 'public, max-age=0, s-maxage=86400', true);
        $page->setHeader('X-Magento-Tags', 'cat_p_' . $productId, true);
        $kernel = $this->_objectManager->get(Kernel::class);
        $kernel->process($page);

        $this->assertNotFalse($kernel->load(), 'The page cache serves the stored product page.');
    }

    /**
     * Point the request at a GET for the path, as the page cache's key reads it.
     *
     * @param string $path
     * @return void
     */
    private function pointRequestAt(string $path): void
    {
        // A leading slash, as REQUEST_URI has on a real request and as core's controller tests write
        // it: core's base-URL check (web/url/redirect_to_base, BaseUrlChecker) looks for the base URL's
        // path "/" in the request URI and answers 302 to the base URL when it is absent, which a
        // slash-less product URL such as "name.html" would trigger.
        $uri     = '/' . ltrim($path, '/');
        $request = $this->getRequest();
        $request->setMethod('GET');
        $request->setDispatched(false);
        $request->setRequestUri($uri);
        $request->setUri($uri);
    }

    /**
     * Run a GET as AbstractController::dispatch() does, and return the response Http::launch() gave.
     *
     * @param string $path
     * @return HttpResponse
     */
    private function launch(string $path): HttpResponse
    {
        $this->pointRequestAt($path);

        /** @var HttpResponse $response */
        $response = $this->_objectManager->get(Http::class)->launch();

        return $response;
    }

    /**
     * The built-in page cache's debug header (sent in developer mode, which the test framework runs).
     *
     * @param HttpResponse $response
     * @return string
     */
    private function cacheDebug(HttpResponse $response): string
    {
        $header = $response->getHeader('X-Magento-Cache-Debug');

        return $header ? (string) $header->getFieldValue() : '';
    }
}

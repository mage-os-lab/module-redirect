<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Cms\Api\GetPageByIdentifierInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;

/**
 * Storefront requests for acceptance tests built on Magento\TestFramework\TestCase\AbstractController.
 *
 * A request goes through AbstractController::dispatch(), so the whole front controller runs: the
 * router list (ours at 18, urlrewrite at 20), the actions, and the not-found handlers. A test method
 * makes one request at most: a second dispatch in one integration test inherits core's request state.
 * Work that is not a request (saving rules, calling the matcher) is fine; endRequest()
 * (CrossesRequestBoundaries) ends the request for the module's request-scoped state.
 */
trait StorefrontRequests
{
    use CrossesRequestBoundaries;

    /**
     * Send a request for a path relative to the store's base URL; the query string may be included.
     *
     * @param string $path No leading slash, as core's controller tests write it
     * @param string $method GET, HEAD or POST
     * @return HttpResponse
     */
    protected function send(string $path, string $method = 'GET'): HttpResponse
    {
        $this->getRequest()->setMethod($method);
        // Leading slash: see Ac14PageCacheTest::launch() on core's base-URL check.
        $this->dispatch('/' . ltrim($path, '/'));

        /** @var HttpResponse $response */
        $response = $this->getResponse();

        return $response;
    }

    /**
     * Assert a redirect: the status code and the exact Location.
     *
     * @param HttpResponse $response
     * @param int $status
     * @param string $location
     * @return void
     */
    protected function assertRedirectsTo(HttpResponse $response, int $status, string $location): void
    {
        $this->assertSame($status, $response->getHttpResponseCode(), 'Status code. ' . $this->describe($response));
        $this->assertSame($location, $this->location($response), 'Location.');
    }

    /**
     * Assert that the response is not a redirect and has the given status.
     *
     * @param HttpResponse $response
     * @param int $status
     * @return void
     */
    protected function assertNotRedirected(HttpResponse $response, int $status): void
    {
        $this->assertNull($this->location($response), 'No Location. ' . $this->describe($response));
        $this->assertSame($status, $response->getHttpResponseCode(), 'Status code. ' . $this->describe($response));
    }

    /**
     * The response's Location header, or null.
     *
     * @param HttpResponse $response
     * @return string|null
     */
    protected function location(HttpResponse $response): ?string
    {
        $header = $response->getHeader('Location');

        return $header ? (string) $header->getFieldValue() : null;
    }

    /**
     * The response's Cache-Control header, or ''.
     *
     * @param HttpResponse $response
     * @return string
     */
    protected function cacheControl(HttpResponse $response): string
    {
        $header = $response->getHeader('Cache-Control');

        return $header ? (string) $header->getFieldValue() : '';
    }

    /**
     * Status and Location, for failure messages.
     *
     * @param HttpResponse $response
     * @return string
     */
    protected function describe(HttpResponse $response): string
    {
        return \sprintf(
            'Got %d, Location %s.',
            $response->getHttpResponseCode(),
            $this->location($response) ?? '(none)'
        );
    }

    /**
     * The store view's base link URL, which every relative target is placed under (PLAN-I §6.4 step 7).
     *
     * @param int|null $storeId Null for the current store view
     * @return string
     */
    protected function baseLinkUrl(?int $storeId = null): string
    {
        return (string) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)
            ->getStore($storeId)
            ->getBaseUrl(UrlInterface::URL_TYPE_LINK);
    }

    /**
     * The current store view's ID.
     *
     * @return int
     */
    protected function currentStoreId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getStore()->getId();
    }

    /**
     * The title of the CMS page the store view serves for a 404 (web/default/cms_no_route).
     *
     * @param int $storeId
     * @return string
     */
    protected function noRoutePageTitle(int $storeId): string
    {
        $objectManager = Bootstrap::getObjectManager();
        $configured    = (string) $objectManager->get(ScopeConfigInterface::class)
            ->getValue('web/default/cms_no_route', ScopeInterface::SCOPE_STORE, $storeId);
        $identifier    = explode('|', $configured)[0];

        return (string) $objectManager->get(GetPageByIdentifierInterface::class)
            ->execute($identifier, $storeId)
            ->getTitle();
    }
}

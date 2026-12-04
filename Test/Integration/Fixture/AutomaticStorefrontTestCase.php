<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Base for the automatic-redirect acceptance tests that make one storefront request
 * (PLAN-I §7 AC-21 to AC-28).
 *
 * Concrete classes declare `@magentoAppArea frontend`, `@magentoAppIsolation enabled` and
 * `@magentoDbIsolation disabled`; see StorefrontTestCase. A test method makes one request at most.
 */
abstract class AutomaticStorefrontTestCase extends StorefrontTestCase
{
    use BuildsCatalog;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteCatalog();
        parent::tearDown();
    }

    /**
     * Send a request with another store view current, as core's own controller tests do.
     *
     * @param string $path
     * @param int $storeId
     * @return HttpResponse
     */
    protected function sendOnStore(string $path, int $storeId): HttpResponse
    {
        $storeManager = $this->_objectManager->get(StoreManagerInterface::class);
        $before       = (int) $storeManager->getStore()->getId();
        try {
            $storeManager->setCurrentStore($storeId);

            return $this->send($path);
        } finally {
            $storeManager->setCurrentStore($before);
        }
    }

    /**
     * Assert that a response is a product page (200) of the product.
     *
     * @param HttpResponse $response
     * @param string $productName
     * @return void
     */
    protected function assertProductPage(HttpResponse $response, string $productName): void
    {
        $this->assertNotRedirected($response, 200);
        $this->assertStringContainsString($productName, (string) $response->getBody());
    }
}

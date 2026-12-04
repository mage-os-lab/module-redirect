<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;

/**
 * PLAN-I §7 AC-6 through the storefront: the router asks for the store view the request is for.
 *
 * Store B is in the default website with the default base URL, so the request stays on it; it is
 * made current as core's own Catalog\Controller\Product\ViewTest does.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac06StoreScopeRequestTest extends StorefrontTestCase
{
    use EntityUrls;

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testAStoreBRuleDoesNotRedirectOnStoreA(): void
    {
        $this->rule([
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [$this->fixtureId('store_b')],
        ]);

        $this->assertNotRedirected($this->send($this->prefix . 'old'), 404);
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testAStoreBRuleRedirectsOnStoreB(): void
    {
        $storeManager = $this->_objectManager->get(StoreManagerInterface::class);
        $storeA       = (int) $storeManager->getStore()->getId();
        $storeB       = $this->fixtureId('store_b');
        $this->rule([
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [$storeB],
        ]);

        try {
            $storeManager->setCurrentStore($storeB);
            $response = $this->send($this->prefix . 'old');
        } finally {
            $storeManager->setCurrentStore($storeA);
        }

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl($storeB) . $this->prefix . 'new');
    }
}

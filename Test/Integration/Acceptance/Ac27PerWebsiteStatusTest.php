<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Store\Test\Fixture\Group as GroupFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\Store\Test\Fixture\Website as WebsiteFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticStorefrontTestCase;

/**
 * PLAN-I §7 AC-27: a product disabled on website 1 and enabled on website 2 redirects only on website 1
 * (status is a website-scope attribute; option B reads it in the request's store view, §6.8).
 *
 * Website 2 has its own store group and store view. The product is on both websites, in a category,
 * and disabled for the default store view (so for its website) by the mass update, as an admin does it.
 * The request tests send one request each; the matcher test asks both store views directly.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac27PerWebsiteStatusTest extends AutomaticStorefrontTestCase
{
    /**
     * @return void
     */
    #[DataFixture(WebsiteFixture::class, as: 'website2')]
    #[DataFixture(GroupFixture::class, ['website_id' => '$website2.id$'], 'group2')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group2.id$'], 'store2')]
    public function testWebsiteOneRedirects(): void
    {
        [$product, $category] = $this->disabledOnWebsiteOne();

        $response = $this->send($this->entityPath('product', (int) $product->getId()));

        $this->assertSame(301, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $category->getId(), $this->location($response));
    }

    /**
     * @return void
     */
    #[DataFixture(WebsiteFixture::class, as: 'website2')]
    #[DataFixture(GroupFixture::class, ['website_id' => '$website2.id$'], 'group2')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group2.id$'], 'store2')]
    public function testWebsiteTwoServesTheProductPage(): void
    {
        [$product] = $this->disabledOnWebsiteOne();
        $store2    = $this->fixtureId('store2');

        $response = $this->sendOnStore($this->entityPath('product', (int) $product->getId(), $store2), $store2);

        $this->assertProductPage($response, (string) $product->getName());
    }

    /**
     * The matcher in the not-found stage: an answer for store view 1, none for store view 2.
     *
     * @return void
     */
    #[DataFixture(WebsiteFixture::class, as: 'website2')]
    #[DataFixture(GroupFixture::class, ['website_id' => '$website2.id$'], 'group2')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group2.id$'], 'store2')]
    public function testOnlyStoreViewOneIsAnswered(): void
    {
        [$product] = $this->disabledOnWebsiteOne();
        $store2    = $this->fixtureId('store2');
        $path      = $this->entityPath('product', (int) $product->getId());

        $one = Bootstrap::getObjectManager()->get(RedirectMatcherInterface::class)
            ->match($path, '', $this->defaultStoreViewId(), RedirectMatcherInterface::STAGE_NOT_FOUND);
        $this->endRequest();
        $two = Bootstrap::getObjectManager()->get(RedirectMatcherInterface::class)
            ->match($path, '', $store2, RedirectMatcherInterface::STAGE_NOT_FOUND);

        $this->assertNotNull($one, 'Disabled on website 1: answered.');
        $this->assertNull($two, 'Enabled on website 2: not an option B case.');
    }

    /**
     * A product on both websites, switched on in every store view, disabled for the default store view.
     *
     * @return array{0: \Magento\Catalog\Model\Product, 1: \Magento\Catalog\Api\Data\CategoryInterface}
     */
    private function disabledOnWebsiteOne(): array
    {
        $this->automatic('disabled_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', [
            'status'       => Status::STATUS_ENABLED,
            'website_ids'  => [$this->defaultWebsiteId(), $this->fixtureId('website2')],
            'category_ids' => [(int) $category->getId()],
        ]);
        Bootstrap::getObjectManager()->get(Action::class)->updateAttributes(
            [(int) $product->getId()],
            ['status' => Status::STATUS_DISABLED],
            $this->defaultStoreViewId()
        );

        return [$product, $category];
    }
}

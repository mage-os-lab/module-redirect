<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Action;
use Magento\Store\Test\Fixture\Group as GroupFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\Store\Test\Fixture\Website as WebsiteFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §7 AC-24: removing a product from a website creates the automatic rules for that website's
 * store views, by a single save and by the mass "Update attributes" action
 * (`Action::updateWebsites`). The store view of the website the product stays on gets none.
 *
 * Built on a second website with its own store group and store view; the product is on both
 * websites, saved after the store view exists so core writes its rewrites there too.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac24WebsiteRemovalTest extends AutomaticTestCase
{
    /**
     * @return void
     */
    #[DataFixture(WebsiteFixture::class, as: 'website2')]
    #[DataFixture(GroupFixture::class, ['website_id' => '$website2.id$'], 'group2')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group2.id$'], 'store2')]
    public function testASingleSaveRemovingTheWebsiteMakesRulesForItsStoreViews(): void
    {
        $setup = $this->productOnBothWebsites();

        $edit = $this->editableProduct($setup['productId']);
        $edit->setWebsiteIds([$this->defaultWebsiteId()]);
        $edit->save();

        $this->assertWebsiteTwoOnly($setup);
    }

    /**
     * @return void
     */
    #[DataFixture(WebsiteFixture::class, as: 'website2')]
    #[DataFixture(GroupFixture::class, ['website_id' => '$website2.id$'], 'group2')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group2.id$'], 'store2')]
    public function testTheMassUpdateRemovingTheWebsiteMakesRulesForItsStoreViews(): void
    {
        $setup = $this->productOnBothWebsites();

        Bootstrap::getObjectManager()->get(Action::class)
            ->updateWebsites([$setup['productId']], [$this->fixtureId('website2')], 'remove');

        $this->assertWebsiteTwoOnly($setup);
    }

    /**
     * A product on both websites, in a category, with the module's switch on in every store view.
     *
     * @return array{productId: int, path: string, categoryId: int, store2: int}
     */
    private function productOnBothWebsites(): array
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', [
            'website_ids'  => [$this->defaultWebsiteId(), $this->fixtureId('website2')],
            'category_ids' => [(int) $category->getId()],
        ]);
        $store2 = $this->fixtureId('store2');

        return [
            'productId'  => (int) $product->getId(),
            'path'       => $this->entityPath('product', (int) $product->getId(), $store2),
            'categoryId' => (int) $category->getId(),
            'store2'     => $store2,
        ];
    }

    /**
     * @param array{productId: int, path: string, categoryId: int, store2: int} $setup
     * @return void
     */
    private function assertWebsiteTwoOnly(array $setup): void
    {
        $this->assertAutoRowFor($setup['path'], $setup['store2'], $setup['categoryId']);
        foreach ($this->autoRowsFor($setup['path']) as $rule) {
            $this->assertFalse(
                $this->coversStore($rule, $this->defaultStoreViewId()),
                'The product is still on the default website: no rule covers its store view.'
            );
        }
    }
}

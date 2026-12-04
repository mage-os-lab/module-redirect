<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Visibility;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §7 AC-23: setting a product to Not Visible Individually by a single save, at the default
 * scope and at a store view's scope, creates the automatic rules for its URLs (§6.8: core deletes the
 * rewrites then, so the URLs are removed URLs).
 *
 * Core deletes a hidden product's rewrites for every store view without its own visibility when the
 * save is at All Store Views, and for that one store view only when the save is at a store view
 * (ProductProcessUrlRewriteSavingObserver); the rules follow that.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac23NotVisibleIndividuallyTest extends AutomaticTestCase
{
    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testASaveAtTheDefaultScopeMakesRulesForEveryStoreView(): void
    {
        $storeB = $this->fixtureId('store_b');
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $edit = $this->editableProduct((int) $product->getId());
        $edit->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE);
        $edit->save();

        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->assertAutoRowFor($path, $storeB, (int) $category->getId());
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testASaveAtAStoreViewScopeMakesRulesForThatStoreViewOnly(): void
    {
        $storeB = $this->fixtureId('store_b');
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $edit = $this->editableProduct((int) $product->getId(), $storeB);
        $edit->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE);
        $edit->save();

        $this->assertAutoRowFor($path, $storeB, (int) $category->getId());
        foreach ($this->autoRowsFor($path) as $rule) {
            $this->assertFalse(
                $this->coversStore($rule, $this->defaultStoreViewId()),
                'The default store view still serves the product: no rule covers it.'
            );
        }
    }
}

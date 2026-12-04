<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Visibility;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §7 AC-25 (two of the four ways; Mirasvit's 2.13.1 and 2.14.0 failures, as tests): a mass
 * visibility update (`Action::updateAttributes`) and a REST delete
 * (`ProductRepositoryInterface::deleteById`) each create the automatic rules.
 *
 * The mass update is for the default store view: core deletes a hidden product's rewrites for the
 * action's store view only, so at All Store Views it deletes, and so makes, nothing (F4).
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac25MassAndRestTest extends AutomaticTestCase
{
    /**
     * @return void
     */
    public function testAMassVisibilityUpdateMakesTheRules(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        Bootstrap::getObjectManager()->get(Action::class)->updateAttributes(
            [(int) $product->getId()],
            ['visibility' => Visibility::VISIBILITY_NOT_VISIBLE],
            $this->defaultStoreViewId()
        );

        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
    }

    /**
     * @return void
     */
    public function testARestDeleteMakesTheRules(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $this->asSecureArea(function () use ($product): void {
            $deleted = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class)
                ->deleteById((string) $product->getSku());
            $this->assertTrue($deleted);
        });

        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
    }
}

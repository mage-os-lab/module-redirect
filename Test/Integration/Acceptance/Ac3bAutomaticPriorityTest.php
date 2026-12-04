<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §9 Phase 3b, item 1 / build detail A: an automatic rule gets priority 10.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bAutomaticPriorityTest extends AutomaticTestCase
{
    /**
     * @return void
     */
    public function testAnAutomaticRuleMadeByAProductDeleteGetsPriorityTen(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $this->deleteProductModel((int) $product->getId());

        $row = $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->assertSame(10, $row->getSortOrder());
        $this->assertSame(
            10,
            $this->rules()->getById((int) $row->getRedirectId())->getSortOrder(),
            'As stored.'
        );
    }
}

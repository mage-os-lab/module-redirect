<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticAdminTestCase;

/**
 * PLAN-I §7 AC-25 (fourth way): the admin product grid's mass delete
 * (`backend/catalog/product/massDelete`) creates the automatic rules.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac25AdminMassDeleteTest extends AutomaticAdminTestCase
{
    /**
     * @return void
     */
    public function testAnAdminMassDeleteMakesTheRules(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $first    = $this->product('one', ['category_ids' => [(int) $category->getId()]]);
        $second   = $this->product('two', ['category_ids' => [(int) $category->getId()]]);
        $paths    = [
            $this->entityPath('product', (int) $first->getId()),
            $this->entityPath('product', (int) $second->getId()),
        ];

        $this->getRequest()->setMethod(HttpRequest::METHOD_POST);
        $this->getRequest()->setParams([
            'selected'  => [(int) $first->getId(), (int) $second->getId()],
            'namespace' => 'product_listing',
        ]);
        $this->dispatch('backend/catalog/product/massDelete/');

        $this->assertRedirect($this->stringContains('catalog/product'));
        foreach ($paths as $path) {
            $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        }
    }
}

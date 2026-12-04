<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticStorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-28: both switches default off; a fresh install changes nothing. Nothing here sets an
 * `automatic/*` value: deleting or hiding a product creates no rows, and a disabled product's URL is a
 * plain 404. §6.6 defaults are read for the rest of the settings.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac28DefaultsOffTest extends AutomaticStorefrontTestCase
{
    /**
     * @dataProvider defaults
     * @param string $key
     * @param string $expected
     * @return void
     */
    #[DataProvider('defaults')]
    public function testTheSettingsDefaultAsPlanned(string $key, string $expected): void
    {
        $value = $this->_objectManager->get(ScopeConfigInterface::class)
            ->getValue('mageos_redirect/automatic/' . $key, ScopeInterface::SCOPE_STORE, 'default');

        $this->assertSame($expected, (string) $value);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function defaults(): array
    {
        return [
            'disabled_products' => ['disabled_products', '0'],
            'removed_products'  => ['removed_products', '0'],
            'redirect_type'     => ['redirect_type', '301'],
            'fallback'          => ['fallback', 'home'],
            'fallback_url'      => ['fallback_url', ''],
            'lifetime_days'     => ['lifetime_days', ''],
        ];
    }

    /**
     * @return void
     */
    public function testDeletingAProductCreatesNoRows(): void
    {
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);

        $this->deleteProductModel((int) $product->getId());

        $this->assertNoAutoRows();
    }

    /**
     * @return void
     */
    public function testNotVisibleIndividuallyCreatesNoRows(): void
    {
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);

        $edit = $this->editableProduct((int) $product->getId());
        $edit->setVisibility(Visibility::VISIBILITY_NOT_VISIBLE);
        $edit->save();

        $this->assertNoAutoRows();
    }

    /**
     * @return void
     */
    public function testADisabledProductsUrlIsAPlain404(): void
    {
        $category = $this->category('a');
        $product  = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $category->getId()],
        ]);

        $this->assertNotRedirected($this->send($this->entityPath('product', (int) $product->getId())), 404);
    }
}

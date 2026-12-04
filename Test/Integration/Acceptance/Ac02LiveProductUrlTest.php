<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;

/**
 * PLAN-I §7 AC-2: an always-apply rule over a live product URL wins over the product page. (L)
 *
 * The router runs at 18, before urlrewrite (20), so the product page never renders. The same URL is
 * requested first without the rule, to show it is a live product page.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac02LiveProductUrlTest extends StorefrontTestCase
{
    use EntityUrls;

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testWithoutARuleTheProductPageIsServed(): void
    {
        $path = $this->productPath('product');
        $name = (string) DataFixtureStorageManager::getStorage()->get('product')->getName();

        $live = $this->send($path);
        $this->assertSame(200, $live->getHttpResponseCode(), 'Without a rule the product page is served.');
        $this->assertStringContainsString($name, (string) $live->getBody());
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testARuleOverALiveProductUrlWinsOverTheProductPage(): void
    {
        $path = $this->productPath('product');
        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'elsewhere']);

        $this->assertRedirectsTo($this->send($path), 301, $this->baseLinkUrl() . $this->prefix . 'elsewhere');
    }
}

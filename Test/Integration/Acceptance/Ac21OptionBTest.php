<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticStorefrontTestCase;

/**
 * PLAN-I §7 AC-21, option B (§6.8): with `automatic/disabled_products` on, a disabled product's own URL
 * 301s to a category URL of that store (its deepest active category); with
 * `generate_category_product_rewrites` = 1 its category-path URL 301s to that category; with the
 * default (0) the category-path URL is a plain 404 where core stored none (not on 2.4.7: see that
 * test); switched off it is a 404, as before;
 * re-enabled it serves the product page; a manual not-found-only rule on the URL wins.
 * AC-21 also falsifies F11 (the product is found by its path through UrlFinderInterface).
 *
 * The product sits in category A and in A's child B, so "deepest" (B) and "the URL's own category"
 * (A, on a category-path URL) are different answers. One request per test method.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac21OptionBTest extends AutomaticStorefrontTestCase
{
    /**
     * @return void
     */
    public function testADisabledProductsOwnUrlRedirectsToItsDeepestActiveCategory(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $categoryB = $this->category('b', (int) $categoryA->getId());
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId(), (int) $categoryB->getId()],
        ]);
        $path = $this->entityPath('product', (int) $product->getId());

        $response = $this->send($path);

        $this->assertSame(301, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $categoryB->getId(), $this->location($response), null, 'Deepest.');
    }

    /**
     * @return void
     */
    public function testWithCategoryPathRewritesTheCategoryPathUrlRedirectsToThatCategory(): void
    {
        $this->categoryPathRewrites(true);
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $categoryB = $this->category('b', (int) $categoryA->getId());
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId(), (int) $categoryB->getId()],
        ]);
        $path = $this->categoryPathOf((int) $product->getId(), (int) $categoryA->getId());
        $this->assertNotNull($path, 'Core stored a category-path rewrite for category A (the fixture is sound).');

        $response = $this->send((string) $path);

        $this->assertSame(301, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $categoryA->getId(), $this->location($response), null, 'The URL\'s own.');
    }

    /**
     * With the default (category-path rewrites off) the category path was never stored, so it is
     * not found even though the product's own URL redirects (the control is the first test).
     *
     * Skipped where core stored the path anyway. Magento 2.4.7's URL generation for All Store Views,
     * which a new product's save also goes through, ignores the setting (2.4.9 checks it). There the
     * category path is stored and redirects, which the test above covers.
     *
     * @return void
     */
    public function testWithTheDefaultTheCategoryPathUrlIsAPlain404(): void
    {
        $this->categoryPathRewrites(false);
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId()],
        ]);
        $categoryUrl = $this->entityPath('category', (int) $categoryA->getId());
        $suffix      = (string) $this->_objectManager->get(\Magento\Framework\App\Config\ScopeConfigInterface::class)
            ->getValue('catalog/seo/product_url_suffix');
        $categoryKey = preg_replace('#\.[a-z]+$#', '', $categoryUrl);
        if ($this->categoryPathOf((int) $product->getId(), (int) $categoryA->getId()) !== null) {
            $this->markTestSkipped(
                'Core stored a category-path rewrite with generate_category_product_rewrites off, as Magento '
                . '2.4.7 does for All Store Views, so there is no unstored category path to request. The '
                . 'stored case is testWithCategoryPathRewritesTheCategoryPathUrlRedirectsToThatCategory.'
            );
        }

        $response = $this->send($categoryKey . '/' . $product->getUrlKey() . $suffix);

        $this->assertNotRedirected($response, 404);
    }

    /**
     * @return void
     */
    public function testSwitchedOffTheDisabledProductsUrlIsNotFound(): void
    {
        $this->automatic('disabled_products', '0');
        $categoryA = $this->category('a');
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId()],
        ]);

        $this->assertNotRedirected($this->send($this->entityPath('product', (int) $product->getId())), 404);
    }

    /**
     * @return void
     */
    public function testReEnabledTheProductPageIsServed(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId()],
        ]);
        $path    = $this->entityPath('product', (int) $product->getId());
        $product = $this->editableProduct((int) $product->getId());
        $product->setStatus(Status::STATUS_ENABLED);
        $product->save();

        $this->assertProductPage($this->send($path), (string) $product->getName());
    }

    /**
     * @return void
     */
    public function testAManualNotFoundOnlyRuleOnTheSameUrlWins(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId()],
        ]);
        $path = $this->entityPath('product', (int) $product->getId());
        $this->rule([
            'request_path'   => $path,
            'target_path'    => $this->prefix . 'manual-target',
            'not_found_only' => true,
            'redirect_type'  => 302,
        ]);

        $this->assertRedirectsTo($this->send($path), 302, $this->baseLinkUrl() . $this->prefix . 'manual-target');
    }

    /**
     * `automatic/redirect_type` is the status code of the redirect.
     *
     * @return void
     */
    public function testTheConfiguredRedirectTypeIsUsed(): void
    {
        $this->automatic('disabled_products', '1');
        $this->automatic('redirect_type', '302');
        $categoryA = $this->category('a');
        $product   = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $categoryA->getId()],
        ]);

        $response = $this->send($this->entityPath('product', (int) $product->getId()));

        $this->assertSame(302, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $categoryA->getId(), $this->location($response));
    }
}

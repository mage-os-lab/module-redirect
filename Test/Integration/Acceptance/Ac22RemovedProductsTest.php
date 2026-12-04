<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticStorefrontTestCase;

/**
 * PLAN-I §7 AC-22: deleting a product with `automatic/removed_products` on creates one automatic rule
 * (source auto, not-found-only, target category) for every store view's URLs, 301 history included;
 * those URLs redirect; a new product taking the URL key wins; with `lifetime_days` set the rows carry
 * `expires_at`. Rows are read through the repository. An existing rule for the path and store is not
 * replaced (§6.8).
 *
 * "For every store view" is checked as coverage (a rule listing both store views, or one rule per
 * store view): §6.8 says one rule per path, not which shape.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac22RemovedProductsTest extends AutomaticStorefrontTestCase
{
    /**
     * @return void
     */
    public function testDeletingAProductMakesAnAutomaticRuleForItsUrl(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $this->deleteProductModel((int) $product->getId());

        $row = $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->assertSame(RedirectInterface::SOURCE_AUTO, $row->getSource());
        $this->assertSame(301, $row->getRedirectType(), 'The default `automatic/redirect_type`.');
        $this->assertNull($row->getExpiresAt(), 'No lifetime configured: the rule never expires.');
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testItCoversEveryStoreViewsUrls(): void
    {
        $storeB = $this->fixtureId('store_b');
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $this->assertTrue(
            $this->hasCategoryRewrite((int) $category->getId(), $storeB),
            'Precondition: the category has a URL in store view B.'
        );
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());
        $this->assertSame($path, $this->entityPath('product', (int) $product->getId(), $storeB), 'Same key in B.');

        $this->deleteProductModel((int) $product->getId());

        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->assertAutoRowFor($path, $storeB, (int) $category->getId());
    }

    /**
     * @return void
     */
    public function testThe301HistoryUrlsAreIncluded(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $oldPath  = $this->entityPath('product', (int) $product->getId());

        $edit = $this->editableProduct((int) $product->getId());
        $edit->setUrlKey($this->keyBase() . '-renamed');
        $edit->setData('save_rewrites_history', true);
        $edit->save();
        $newPath = $this->entityPath('product', (int) $product->getId());
        $this->assertNotSame($oldPath, $newPath, 'The key changed.');
        $this->assertSame(
            301,
            $this->rewriteRedirectType($oldPath, $this->defaultStoreViewId()),
            'Core kept the old path as a 301 history rewrite.'
        );

        $this->deleteProductModel((int) $product->getId());

        $this->assertAutoRowFor($newPath, $this->defaultStoreViewId(), (int) $category->getId());
        $this->assertAutoRowFor($oldPath, $this->defaultStoreViewId(), (int) $category->getId());
    }

    /**
     * @return void
     */
    public function testARemovedUrlRedirectsToTheCategory(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());
        $this->deleteProductModel((int) $product->getId());

        $response = $this->send($path);

        $this->assertSame(301, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $category->getId(), $this->location($response));
    }

    /**
     * @return void
     */
    public function testARemoved301HistoryUrlRedirectsToTheCategory(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $oldPath  = $this->entityPath('product', (int) $product->getId());
        $edit     = $this->editableProduct((int) $product->getId());
        $edit->setUrlKey($this->keyBase() . '-renamed');
        $edit->setData('save_rewrites_history', true);
        $edit->save();
        $this->deleteProductModel((int) $product->getId());

        $response = $this->send($oldPath);

        $this->assertSame(301, $response->getHttpResponseCode(), $this->describe($response));
        $this->assertLocationIsCategory((int) $category->getId(), $this->location($response));
    }

    /**
     * The automatic rule is 404-only, so a new product taking the URL key is served, not redirected.
     *
     * @return void
     */
    public function testANewProductTakingTheUrlKeyWins(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $old      = $this->product('old', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $old->getId());
        $key      = (string) $old->getUrlKey();
        $this->deleteProductModel((int) $old->getId());
        $new = $this->product('new', ['url_key' => $key, 'category_ids' => [(int) $category->getId()]]);
        $this->assertSame($path, $this->entityPath('product', (int) $new->getId()), 'The new product has the URL.');

        $this->assertProductPage($this->send($path), (string) $new->getName());
    }

    /**
     * @return void
     */
    public function testLifetimeDaysSetsExpiresAt(): void
    {
        $this->automatic('removed_products', '1');
        $this->automatic('lifetime_days', '30');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());

        $this->deleteProductModel((int) $product->getId());

        $row = $this->assertAutoRowFor($path, $this->defaultStoreViewId());
        $this->assertNotNull($row->getExpiresAt(), 'The row carries expires_at.');
        $this->assertEqualsWithDelta(
            time() + 30 * 86400,
            (int) strtotime($row->getExpiresAt() . ' UTC'),
            600,
            'expires_at (UTC) is now + 30 days.'
        );
    }

    /**
     * §6.8: "unless a rule already exists for that path and store".
     *
     * @return void
     */
    public function testAnExistingRuleForThePathAndStoreIsKept(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());
        $manual   = $this->rule([
            'request_path'   => $path,
            'target_path'    => $this->prefix . 'manual-target',
            'not_found_only' => true,
            'store_ids'      => [0],
        ]);
        $this->deleteProductModel((int) $product->getId());

        $this->assertSame([], $this->autoRowsFor($path), 'No automatic rule beside the manual one.');
        $this->assertSame(
            $this->prefix . 'manual-target',
            $this->rules()->getById((int) $manual->getRedirectId())->getTargetPath(),
            'The manual rule is unchanged.'
        );
    }
}

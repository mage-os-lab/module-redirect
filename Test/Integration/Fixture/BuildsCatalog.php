<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogUrlRewrite\Model\Category\Plugin\Storage as CategoryProductStoragePlugin;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Interception\PluginListInterface;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Interception\PluginList as TestPluginList;
use Magento\TestFramework\ObjectManager as TestObjectManager;
use Magento\UrlRewrite\Model\Storage\DbStorage;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Catalogue entities for the automatic-redirect acceptance tests (PLAN-I §7 AC-21 to AC-28).
 *
 * Products and categories are built here, through core's models and repositories, rather than with
 * core's `Test\Fixture` classes: a test must delete, rename and re-save products mid-test, and the
 * fixture classes revert by deleting a product that may by then be gone. Everything a test makes is
 * removed by deleteCatalog(), products first.
 *
 * URL keys, SKUs and category names all start with the test's own key (`ac22-6578c0a1b2c3d`, the
 * prefix without its slash), so a rule the module creates for any of their URLs is found, and
 * deleted, by that one prefix, and a run that died cannot collide with the next.
 *
 * Before it builds anything, it gives core's category/product rewrite link plugin the URL finder the
 * admin's saves use (rebuildCategoryProductStoragePlugin()): on Magento 2.4.7 a storefront-area save
 * of a product with categories otherwise fails in core. The rebuilt plugin serves the rest of the
 * test, a test's own product edits and mass actions included.
 *
 * Needs the using class to have `$prefix` (as StorefrontTestCase and MatcherTestCase do),
 * ManagesRules, and PHPUnit's assertions.
 */
trait BuildsCatalog
{
    use EntityUrls;

    /**
     * IDs of the products this test made.
     *
     * @var int[]|null
     */
    private ?array $productIds = [];

    /**
     * IDs of the categories this test made.
     *
     * @var int[]|null
     */
    private ?array $categoryIds = [];

    /**
     * The key every URL key, SKU and category name of this test starts with.
     *
     * @return string
     */
    protected function keyBase(): string
    {
        return rtrim((string) $this->prefix, '/');
    }

    /**
     * Set a configuration value for the default scope and every store view that exists now.
     *
     * In memory only, as `@magentoConfigFixture` does; set it after the store-view fixtures ran.
     *
     * @param string $path
     * @param string $value
     * @return void
     */
    protected function setConfigEverywhere(string $path, string $value): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $config        = $objectManager->get(MutableScopeConfigInterface::class);
        $config->setValue($path, $value, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        foreach ($objectManager->get(StoreManagerInterface::class)->getStores() as $store) {
            $config->setValue($path, $value, ScopeInterface::SCOPE_STORE, $store->getCode());
        }
    }

    /**
     * Set one of the `mageos_redirect/automatic/*` settings (PLAN-I §6.6) for every store view.
     *
     * @param string $key disabled_products, removed_products, redirect_type, fallback, fallback_url
     *                    or lifetime_days
     * @param string $value
     * @return void
     */
    protected function automatic(string $key, string $value): void
    {
        $this->setConfigEverywhere('mageos_redirect/automatic/' . $key, $value);
    }

    /**
     * Switch core's "use categories path for product URLs" on or off (`generate_category_product_rewrites`).
     *
     * Set it before the product is saved: core writes the category-path rewrites at save time.
     *
     * @param bool $on
     * @return void
     */
    protected function categoryPathRewrites(bool $on): void
    {
        $this->setConfigEverywhere('catalog/seo/generate_category_product_rewrites', $on ? '1' : '0');
    }

    /**
     * The root category of a store view's store group.
     *
     * @param int|null $storeId Null for the default store view
     * @return int
     */
    protected function rootCategoryId(?int $storeId = null): int
    {
        $storeManager = Bootstrap::getObjectManager()->get(StoreManagerInterface::class);
        $store        = $storeId === null ? $storeManager->getDefaultStoreView() : $storeManager->getStore($storeId);

        return (int) $store->getGroup()->getRootCategoryId();
    }

    /**
     * The default store view's ID.
     *
     * @return int
     */
    protected function defaultStoreViewId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }

    /**
     * The default website's ID.
     *
     * @return int
     */
    protected function defaultWebsiteId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)
            ->getDefaultStoreView()
            ->getWebsiteId();
    }

    /**
     * Make a category.
     *
     * @param string $name Unique within the test; becomes part of its URL key
     * @param int|null $parentId Null for the default store view's root category
     * @param bool $active
     * @param int|null $position Null leaves it to core (last)
     * @param int|null $storeId The scope to save at; null is All Store Views (store 0)
     * @return CategoryInterface
     */
    protected function category(
        string $name,
        ?int $parentId = null,
        bool $active = true,
        ?int $position = null,
        ?int $storeId = null
    ): CategoryInterface {
        $this->rebuildCategoryProductStoragePlugin();
        $objectManager = Bootstrap::getObjectManager();
        /** @var CategoryInterface $category */
        $category = $objectManager->get(CategoryInterfaceFactory::class)->create();
        $category->setName($this->keyBase() . ' ' . $name);
        $category->setParentId($parentId ?? $this->rootCategoryId());
        $category->setIsActive($active);
        $category->setData('url_key', $this->keyBase() . '-' . $name);
        $category->setData('is_anchor', 1);
        if ($position !== null) {
            $category->setPosition($position);
        }
        $saved = $this->atStore(
            $storeId ?? Store::DEFAULT_STORE_ID,
            static fn () => $objectManager->get(CategoryRepositoryInterface::class)->save($category)
        );
        $this->categoryIds[] = (int) $saved->getId();

        return $saved;
    }

    /**
     * Give core's category/product rewrite link plugin the URL finder the admin's saves use.
     *
     * Why: on Magento 2.4.7, saving a product that has categories in the storefront area fails in
     * core while `catalog/seo/generate_category_product_rewrites` is 0, the default.
     * 1. Core 2.4.7 writes the product's category-path rewrites whatever that setting says (its
     *    global-scope generation ignores it; 2.4.9 checks it).
     * 2. `CatalogUrlRewrite\Model\Category\Plugin\Storage` reads them back through
     *    `UrlFinderInterface`. In the frontend area that is `CompositeUrlFinder`, which at setting 0
     *    includes `CatalogUrlRewrite\Model\Storage\DynamicStorage`. That class's join overwrites
     *    `url_rewrite_id` with NULL.
     * 3. The plugin's insert into `catalog_url_rewrite_product_category` then fails: "cannot be null",
     *    or the foreign key when several rows are inserted.
     *
     * Admin, REST and queue saves never hit it: their finder is the global preference,
     * `UrlRewrite\Model\Storage\DbStorage`. So the plugin is built here with that finder, registered
     * as the shared instance, and the interception plugin list reset so it stops handing out the one
     * it cached (a store-view fixture's save builds that one before the test runs). The test framework
     * resets the list the same way when it restores its object manager. Nothing else changes: the
     * storefront's own finder, the area and its preferences stay as they are.
     *
     * Remove this once 2.4.7 leaves the supported range.
     *
     * @return void
     */
    private function rebuildCategoryProductStoragePlugin(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $pluginList    = $objectManager->get(PluginListInterface::class);
        if (!$objectManager instanceof TestObjectManager || !$pluginList instanceof TestPluginList) {
            throw new \LogicException(\sprintf(
                'Expected the integration framework\'s object manager and plugin list, got %s and %s.',
                $objectManager::class,
                $pluginList::class
            ));
        }
        $objectManager->addSharedInstance(
            $objectManager->create(
                CategoryProductStoragePlugin::class,
                ['urlFinder' => $objectManager->get(DbStorage::class)]
            ),
            CategoryProductStoragePlugin::class
        );
        $pluginList->reset();
    }

    /**
     * Run work with a store as the current one, then restore the previous current store.
     *
     * The category repository stamps the current store on a category it saves; in an integration test
     * that is the default store view, so core would write the category's URL for that store view only. A
     * merchant's category saved at All Store Views (store 0) gets URLs in every store view under its
     * root, which is what the tests need.
     *
     * @param int $storeId
     * @param callable $work
     * @return mixed
     */
    protected function atStore(int $storeId, callable $work): mixed
    {
        $storeManager = Bootstrap::getObjectManager()->get(StoreManagerInterface::class);
        $before       = (int) $storeManager->getStore()->getId();
        try {
            $storeManager->setCurrentStore($storeId);

            return $work();
        } finally {
            $storeManager->setCurrentStore($before);
        }
    }

    /**
     * Set a category's active flag and save it.
     *
     * @param int $categoryId
     * @param bool $active
     * @return void
     */
    protected function setCategoryActive(int $categoryId, bool $active): void
    {
        $this->atStore(Store::DEFAULT_STORE_ID, static function () use ($categoryId, $active): void {
            $repository = Bootstrap::getObjectManager()->get(CategoryRepositoryInterface::class);
            $category   = $repository->get($categoryId);
            $category->setIsActive($active);
            $repository->save($category);
        });
    }

    /**
     * Make a simple product, saved as the admin form saves one (the model's save).
     *
     * Keys of `$data`, all optional: `status` (default enabled), `visibility` (default Catalog,
     * Search), `website_ids` (default: the default website), `category_ids`, `url_key` (used as
     * given; default `<key base>-<name>`).
     *
     * @param string $name Unique within the test
     * @param array<string, mixed> $data
     * @return Product
     */
    protected function product(string $name, array $data = []): Product
    {
        $data += [
            'status'       => Status::STATUS_ENABLED,
            'visibility'   => Visibility::VISIBILITY_BOTH,
            'website_ids'  => [$this->defaultWebsiteId()],
            'category_ids' => [],
            'url_key'      => $this->keyBase() . '-' . $name,
        ];

        $this->rebuildCategoryProductStoragePlugin();
        /** @var Product $product */
        $product = Bootstrap::getObjectManager()->create(Product::class);
        $product->setTypeId('simple')
            ->setAttributeSetId(4)
            ->setName($this->keyBase() . ' ' . $name)
            ->setSku($this->keyBase() . '-' . $name)
            ->setPrice(10)
            ->setWeight(1)
            ->setStatus((int) $data['status'])
            ->setVisibility((int) $data['visibility'])
            ->setUrlKey((string) $data['url_key'])
            ->setWebsiteIds(array_map('intval', $data['website_ids']))
            ->setCategoryIds(array_map('intval', $data['category_ids']))
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_qty_decimal' => 0, 'is_in_stock' => 1]);
        $product->save();
        $this->productIds[] = (int) $product->getId();

        return $product;
    }

    /**
     * A product loaded for editing, in a store view's scope (0 = All Store Views).
     *
     * @param int $productId
     * @param int $storeId
     * @return Product
     */
    protected function editableProduct(int $productId, int $storeId = 0): Product
    {
        /** @var Product $product */
        $product = Bootstrap::getObjectManager()->create(Product::class);
        $product->setStoreId($storeId)->load($productId);
        $this->assertNotEmpty($product->getId(), 'The product to edit exists.');

        return $product;
    }

    /**
     * Delete a product the way an admin does (the model's delete), allowed as core's admin is.
     *
     * @param int $productId
     * @return void
     */
    protected function deleteProductModel(int $productId): void
    {
        $this->asSecureArea(function () use ($productId): void {
            $this->editableProduct($productId)->delete();
        });
    }

    /**
     * Run work with core's "secure area" flag set, as the admin's delete actions run.
     *
     * @param callable $work
     * @return void
     */
    protected function asSecureArea(callable $work): void
    {
        $registry = Bootstrap::getObjectManager()->get(Registry::class);
        $before   = $registry->registry('isSecureArea');
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        try {
            $work();
        } finally {
            $registry->unregister('isSecureArea');
            if ($before !== null) {
                $registry->register('isSecureArea', $before);
            }
        }
    }

    /**
     * Delete what the test made: products first (the module may react), then categories.
     *
     * The module's automatic settings are switched off first, so tidying up creates no rules.
     * What the module created for the test's URLs is deleted by deleteAutomaticRows().
     *
     * @return void
     */
    protected function deleteCatalog(): void
    {
        $this->automatic('removed_products', '0');
        $objectManager = Bootstrap::getObjectManager();
        $this->asSecureArea(function () use ($objectManager): void {
            foreach (array_reverse($this->productIds ?? []) as $productId) {
                /** @var Product $product */
                $product = $objectManager->create(Product::class);
                $product->load($productId);
                if ($product->getId()) {
                    $product->delete();
                }
            }
            $repository = $objectManager->get(CategoryRepositoryInterface::class);
            foreach (array_reverse($this->categoryIds ?? []) as $categoryId) {
                try {
                    $repository->deleteByIdentifier($categoryId);
                } catch (NoSuchEntityException) {
                    // A parent's delete took it, or the test deleted it.
                }
            }
        });
        $this->productIds  = [];
        $this->categoryIds = [];
        $this->deleteRulesUnder($this->keyBase());
    }

    /**
     * The automatic rules (source auto) the module created for this test's URLs.
     *
     * @return RedirectInterface[]
     */
    protected function autoRows(): array
    {
        return array_values(array_filter(
            $this->rulesUnder($this->keyBase()),
            static fn (RedirectInterface $rule): bool => $rule->getSource() === RedirectInterface::SOURCE_AUTO
        ));
    }

    /**
     * The automatic rules for one request path, normalised as the module stores it.
     *
     * @param string $path
     * @return RedirectInterface[]
     */
    protected function autoRowsFor(string $path): array
    {
        $path = trim($path, '/');

        return array_values(array_filter(
            $this->autoRows(),
            static fn (RedirectInterface $rule): bool => $rule->getRequestPath() === $path
        ));
    }

    /**
     * Whether a rule applies in a store view (its own, or all store views).
     *
     * @param RedirectInterface $rule
     * @param int $storeId
     * @return bool
     */
    protected function coversStore(RedirectInterface $rule, int $storeId): bool
    {
        $storeIds = array_map('intval', $rule->getStoreIds());

        return \in_array(0, $storeIds, true) || \in_array($storeId, $storeIds, true);
    }

    /**
     * Assert that the module made an automatic rule for a path, covering a store view.
     *
     * "Covering" because PLAN-I §6.8 says one rule per path, not whether a rule lists several store
     * views or one rule is made per store view: either is right.
     *
     * @param string $path
     * @param int $storeId
     * @param int|null $categoryId When given, the rule's target category
     * @return RedirectInterface The first rule that covers it
     */
    protected function assertAutoRowFor(string $path, int $storeId, ?int $categoryId = null): RedirectInterface
    {
        foreach ($this->autoRowsFor($path) as $rule) {
            if (!$this->coversStore($rule, $storeId)) {
                continue;
            }
            $this->assertTrue($rule->getNotFoundOnly(), 'An automatic rule is not-found-only.');
            $this->assertSame(RedirectInterface::TARGET_TYPE_CATEGORY, $rule->getTargetType(), 'Target type.');
            $this->assertTrue($rule->getIsActive(), 'The rule is active.');
            if ($categoryId !== null) {
                $this->assertSame($categoryId, $rule->getTargetEntityId(), 'Target category.');
            }

            return $rule;
        }
        $this->fail(\sprintf(
            'No automatic rule covers "%s" in store view %d. Automatic rules under this test: [%s]',
            $path,
            $storeId,
            implode('; ', array_map(
                fn (RedirectInterface $rule): string => $rule->getRequestPath() . ' => ' . $this->storeKey($rule),
                $this->autoRows()
            ))
        ));
    }

    /**
     * Assert that the module made no automatic rule at all for this test's URLs.
     *
     * @param string $message
     * @return void
     */
    protected function assertNoAutoRows(string $message = 'No automatic rule was made.'): void
    {
        $this->assertSame([], array_map(
            fn (RedirectInterface $rule): string => $rule->getRequestPath() . ' => ' . $this->storeKey($rule),
            $this->autoRows()
        ), $message);
    }

    /**
     * The request path a product has in a store view through a category (core's category-path URL).
     *
     * Only stores that generate category-path rewrites have one.
     *
     * @param int $productId
     * @param int $categoryId
     * @param int|null $storeId Null for the default store view
     * @return string|null
     */
    protected function categoryPathOf(int $productId, int $categoryId, ?int $storeId = null): ?string
    {
        $rewrites = Bootstrap::getObjectManager()->get(UrlFinderInterface::class)->findAllByData([
            UrlRewrite::ENTITY_TYPE   => 'product',
            UrlRewrite::ENTITY_ID     => $productId,
            UrlRewrite::STORE_ID      => $storeId ?? $this->defaultStoreViewId(),
            UrlRewrite::REDIRECT_TYPE => 0,
        ]);
        foreach ($rewrites as $rewrite) {
            $metadata = $rewrite->getMetadata();
            if ((int) ($metadata['category_id'] ?? 0) === $categoryId) {
                return (string) $rewrite->getRequestPath();
            }
        }

        return null;
    }

    /**
     * Whether a category has its own URL rewrite in a store view.
     *
     * @param int $categoryId
     * @param int $storeId
     * @return bool
     */
    protected function hasCategoryRewrite(int $categoryId, int $storeId): bool
    {
        return Bootstrap::getObjectManager()->get(UrlFinderInterface::class)->findOneByData([
            UrlRewrite::ENTITY_TYPE   => 'category',
            UrlRewrite::ENTITY_ID     => $categoryId,
            UrlRewrite::STORE_ID      => $storeId,
            UrlRewrite::REDIRECT_TYPE => 0,
        ]) !== null;
    }

    /**
     * The redirect type (0, 301, 302) of core's stored rewrite for a request path, or null if none.
     *
     * @param string $path
     * @param int $storeId
     * @return int|null
     */
    protected function rewriteRedirectType(string $path, int $storeId): ?int
    {
        $rewrite = Bootstrap::getObjectManager()->get(UrlFinderInterface::class)->findOneByData([
            UrlRewrite::REQUEST_PATH => $path,
            UrlRewrite::STORE_ID     => $storeId,
        ]);

        return $rewrite === null ? null : (int) $rewrite->getRedirectType();
    }

    /**
     * Assert that a Location is a category's URL in a store view.
     *
     * @param int $categoryId
     * @param string|null $location
     * @param int|null $storeId Null for the default store view
     * @param string $message
     * @return void
     */
    protected function assertLocationIsCategory(
        int $categoryId,
        ?string $location,
        ?int $storeId = null,
        string $message = ''
    ): void {
        $storeId ??= $this->defaultStoreViewId();
        $this->assertNotNull($location, $message . ' (no Location)');
        $this->assertUrlOn(
            $this->baseLinkUrl($storeId),
            $this->entityPath('category', $categoryId, $storeId),
            $location,
            $message
        );
    }
}

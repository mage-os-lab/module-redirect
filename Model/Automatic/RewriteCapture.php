<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Model\Config;

/**
 * Reads the URLs a product operation is about to remove, and turns the ones that went into rules
 * (PLAN-I §6.8, "removed URLs").
 *
 * Core deletes a product's URL rewrites inside the operation, so the capture points (§6.3) call
 * capture() before it and flush() after it is committed:
 * 1. capture() reads the product rewrites of the affected store views where `removed_products` is
 *    on, 301 history included, and decides each one's category while the product still exists.
 * 2. flush() reads them again and keeps the paths that are gone, so an operation that failed, or
 *    that core decided to leave alone, creates nothing. Then RuleCreator makes the rules.
 *
 * Operations are named by the caller (`delete:12`, `save:12`, `attributes`, `websites`, `import`);
 * capturing under a name replaces what an earlier, never-flushed capture left, and nothing
 * outlives the request.
 *
 * With no category the product can be sent to (an import deletes the rows before the event, taking
 * the category links with them, and an own-URL rewrite names no category), the rule targets the
 * store view's root category. A root category has no page, so the rule's category is "not
 * available" and the configured fallback answers when the URL is requested.
 *
 * @phpstan-type Entry array{product_id: int, store_id: int, request_path: string, category_id: int}
 * @phpstan-type Held array{entries: list<Entry>, products: list<int>, stores: list<int>}
 */
class RewriteCapture implements ResetAfterRequestInterface
{
    /**
     * What each named operation captured, until flush().
     *
     * @var array<string, mixed[]>
     * @phpstan-var array<string, Held>
     */
    private array $pending = [];

    /**
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     * @param UrlFinderInterface $urlFinder
     * @param CategoryChooser $categoryChooser
     * @param RuleCreator $ruleCreator
     * @param StoreRootCategory $storeRootCategory The target of a rule with no category to point at
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlFinderInterface $urlFinder,
        private readonly CategoryChooser $categoryChooser,
        private readonly RuleCreator $ruleCreator,
        private readonly StoreRootCategory $storeRootCategory
    ) {
    }

    /**
     * Read the products' rewrites, before the operation removes them.
     *
     * Costs no query when no store view in scope has `removed_products` on.
     *
     * @param string $operation A name for flush() to ask for
     * @param int[] $productIds
     * @param int[]|null $storeIds Store views the operation affects; null for all
     * @return void
     */
    public function capture(string $operation, array $productIds, ?array $storeIds = null): void
    {
        unset($this->pending[$operation]);
        $this->categoryChooser->_resetState();
        $productIds = $this->ids($productIds);
        $stores     = $this->enabledStores($storeIds);
        if ($productIds === [] || $stores === []) {
            return;
        }
        $rewrites = $this->rewrites($productIds, $stores);
        if ($rewrites === []) {
            return;
        }

        $this->categoryChooser->preload(array_column($rewrites, 'product_id'));
        $entries = [];
        foreach ($rewrites as $rewrite) {
            $choice    = $this->categoryChooser->choose(
                $rewrite['product_id'],
                $rewrite['store_id'],
                $rewrite['category_id']
            );
            $entries[] = [
                'product_id'   => $rewrite['product_id'],
                'store_id'     => $rewrite['store_id'],
                'request_path' => $rewrite['request_path'],
                'category_id'  => $choice['category_id'] ?? $this->storeRootCategory->idFor($rewrite['store_id']),
            ];
        }
        $this->pending[$operation] = ['entries' => $entries, 'products' => $productIds, 'stores' => $stores];
    }

    /**
     * Drop what an earlier capture under this name left, without capturing anything.
     *
     * Every before hook calls this on its skip branches (nothing to capture, or capture is off):
     * the after hook flushes by name regardless, and in a long-lived process (queue consumer, CLI
     * import, worker) a capture whose operation failed or rolled back would otherwise be flushed by
     * a later, unrelated operation of the same name.
     *
     * @param string $operation As given to capture()
     * @return void
     */
    public function discard(string $operation): void
    {
        unset($this->pending[$operation]);
    }

    /**
     * Whether any store view has capture on, answered from config alone.
     *
     * Costs no query and makes no product call. Lets a capture point return before it touches the
     * product: reading a product's store IDs can query and caches them on the product, where core's
     * own observers read them later.
     *
     * @return bool
     */
    public function isActiveAnywhere(): bool
    {
        return $this->enabledStores(null) !== [];
    }

    /**
     * Create the rules for what the operation removed, after it committed.
     *
     * @param string $operation As given to capture()
     * @param bool $verifyRemoval Check that core really removed each path. Not for the import, whose
     *                            observer may run before core's: there the products are known to be
     *                            deleted, which is what removes the URLs.
     * @return int How many rules were created
     */
    public function flush(string $operation, bool $verifyRemoval = true): int
    {
        $held = $this->pending[$operation] ?? null;
        unset($this->pending[$operation]);
        if ($held === null) {
            return 0;
        }
        $entries = $held['entries'];
        if ($verifyRemoval) {
            $remaining = [];
            foreach ($this->rewrites($held['products'], $held['stores']) as $rewrite) {
                $remaining[] = $rewrite['store_id'] . '/' . strtolower($rewrite['request_path']);
            }
            $remaining = array_flip($remaining);
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool
                    => !isset($remaining[$entry['store_id'] . '/' . strtolower($entry['request_path'])])
            ));
        }

        return $entries === [] ? 0 : $this->ruleCreator->create($entries);
    }

    /**
     * The store views of the given websites.
     *
     * @param array<int|string> $websiteIds As core passes them: numeric strings from a request are fine
     * @return int[]
     */
    public function storeIdsOfWebsites(array $websiteIds): array
    {
        $websiteIds = array_map('intval', $websiteIds);
        $stores     = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (\in_array((int) $store->getWebsiteId(), $websiteIds, true)) {
                $stores[] = (int) $store->getId();
            }
        }

        return $stores;
    }

    /**
     * Forget captures that were never flushed.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->pending = [];
    }

    /**
     * The product rewrites of the products in the store views.
     *
     * @param int[] $productIds
     * @param int[] $storeIds
     * @return mixed[][]
     * @phpstan-return list<array{product_id: int, store_id: int, request_path: string, category_id: int|null}>
     */
    private function rewrites(array $productIds, array $storeIds): array
    {
        $found = $this->urlFinder->findAllByData([
            UrlRewrite::ENTITY_ID   => $productIds,
            UrlRewrite::ENTITY_TYPE => 'product',
            UrlRewrite::STORE_ID    => $storeIds,
        ]);
        $rewrites = [];
        foreach ($found as $rewrite) {
            $category   = $rewrite->getMetadata()['category_id'] ?? null;
            $rewrites[] = [
                'product_id'   => (int) $rewrite->getEntityId(),
                'store_id'     => (int) $rewrite->getStoreId(),
                'request_path' => (string) $rewrite->getRequestPath(),
                'category_id'  => $category === null ? null : (int) $category,
            ];
        }

        return $rewrites;
    }

    /**
     * The store views in scope that keep removed products' URLs: redirects on, and `removed_products` on.
     *
     * @param int[]|null $storeIds
     * @return int[]
     * @phpstan-return list<int>
     */
    private function enabledStores(?array $storeIds): array
    {
        $enabled = [];
        foreach ($this->storeManager->getStores() as $store) {
            $id = (int) $store->getId();
            if (($storeIds === null || \in_array($id, array_map('intval', $storeIds), true))
                && $this->config->isEnabled($id)
                && $this->config->isRemovedProductRedirectEnabled($id)
            ) {
                $enabled[] = $id;
            }
        }

        return $enabled;
    }

    /**
     * Distinct positive IDs.
     *
     * @param int[] $ids
     * @return int[]
     * @phpstan-return list<int>
     */
    private function ids(array $ids): array
    {
        $positive = array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0);

        return array_values(array_unique($positive));
    }
}

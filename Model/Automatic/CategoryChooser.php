<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Automatic\ResourceModel\AssignedCategories;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;

/**
 * Picks the category a removed or disabled product's URL redirects to (PLAN-I §6.8).
 *
 * In order: the category the URL itself belongs to (a stored category-path rewrite carries it in its
 * metadata), if a visitor can reach it in the store view; else the deepest reachable category the
 * product is assigned to, ties going to the lowest position and then the lowest ID. "Reachable" is
 * Lookup::findEntityPath() — the very test the matcher applies to a category target when the rule
 * fires — so the choice made now is one the matcher accepts, unless the category changes later.
 *
 * Operation-scoped: the assignments and category paths read are remembered for one capture (a mass
 * action asks about many products) and forgotten when the next capture starts, so a queue consumer
 * or CLI run, where nothing resets per message, never serves an earlier operation's links.
 */
class CategoryChooser implements ResetAfterRequestInterface
{
    /**
     * Category IDs per product, best first; a product asked about and found with none holds [].
     *
     * @var int[][]
     * @phpstan-var array<int, list<int>>
     */
    private array $assigned = [];

    /**
     * Category URL paths per "store/category"; null when the category is not reachable there.
     *
     * @var array<string, string|null>
     */
    private array $paths = [];

    /**
     * @param AssignedCategories $assignedCategories
     * @param Lookup $lookup
     */
    public function __construct(
        private readonly AssignedCategories $assignedCategories,
        private readonly Lookup $lookup
    ) {
    }

    /**
     * Read the assignments of many products in one query, before choose() asks about each.
     *
     * @param int[] $productIds
     * @return void
     */
    public function preload(array $productIds): void
    {
        $missing = array_values(array_filter(
            array_unique(array_map('intval', $productIds)),
            fn (int $id): bool => !isset($this->assigned[$id])
        ));
        if ($missing === []) {
            return;
        }
        $found = $this->assignedCategories->findByProducts($missing);
        foreach ($missing as $productId) {
            $this->assigned[$productId] = $found[$productId] ?? [];
        }
    }

    /**
     * The category to send a product's URL to in a store view.
     *
     * @param int $productId
     * @param int $storeId
     * @param int|null $ownCategoryId The category the URL belongs to, when it has one
     * @return array{category_id: int, request_path: string}|null Null when no category is reachable
     */
    public function choose(int $productId, int $storeId, ?int $ownCategoryId = null): ?array
    {
        if ($ownCategoryId !== null) {
            $path = $this->pathOf($ownCategoryId, $storeId);
            if ($path !== null) {
                return ['category_id' => $ownCategoryId, 'request_path' => $path];
            }
        }
        $this->preload([$productId]);
        foreach ($this->assigned[$productId] as $categoryId) {
            $path = $this->pathOf($categoryId, $storeId);
            if ($path !== null) {
                return ['category_id' => $categoryId, 'request_path' => $path];
            }
        }

        return null;
    }

    /**
     * Forget what this request read.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->assigned = [];
        $this->paths    = [];
    }

    /**
     * A category's URL path in the store view, or null when a visitor can't reach it there.
     *
     * @param int $categoryId
     * @param int $storeId
     * @return string|null
     */
    private function pathOf(int $categoryId, int $storeId): ?string
    {
        $key = $storeId . '/' . $categoryId;
        if (!\array_key_exists($key, $this->paths)) {
            $this->paths[$key] = $this->lookup->findEntityPath(
                RedirectInterface::TARGET_TYPE_CATEGORY,
                $categoryId,
                $storeId
            );
        }

        return $this->paths[$key];
    }
}

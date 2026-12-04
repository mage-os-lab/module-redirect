<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use Magento\Catalog\Model\Category;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The root category of a store view, as the category tree knows it.
 *
 * A store group stores `Category::ROOT_CATEGORY_ID` (0) as its root category when it has none, and
 * core's install gives the admin group exactly that. Core treats 0 as a normal value there: it is
 * "the tree root", which the category tree itself holds as `Category::TREE_ROOT_ID` (1). Every place
 * of this module that needs a store view's root category asks here, so 0 is translated once and no
 * caller compares a raw group value. Answered from the loaded store and group, with no query.
 */
class StoreRootCategory
{
    /**
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * The ID of the store view's root category; the tree root (1) where the group stores 0.
     *
     * @param int $storeId
     * @return int
     */
    public function idFor(int $storeId): int
    {
        $store = $this->storeManager->getStore($storeId);
        $root  = (int) $this->storeManager->getGroup((string) $store->getStoreGroupId())->getRootCategoryId();

        return $root === Category::ROOT_CATEGORY_ID ? Category::TREE_ROOT_ID : $root;
    }

    /**
     * What a rule's category target means in a store view.
     *
     * Category 0 is the installation root. It applies only in store views whose store (store group)
     * has no root category of its own, where it is the tree root (1) as idFor() answers; in any other
     * store view it doesn't apply, and null says so. Every other ID is itself. Neither the tree root
     * nor 0 has a page, which is the caller's to find out; this only says which category is meant.
     *
     * @param int $categoryId A rule's `target_entity_id`
     * @param int $storeId
     * @return int|null Null where category 0 doesn't apply
     */
    public function resolveTarget(int $categoryId, int $storeId): ?int
    {
        if ($categoryId !== Category::ROOT_CATEGORY_ID) {
            return $categoryId;
        }

        return $this->hasNoRootOfItsOwn($storeId) ? Category::TREE_ROOT_ID : null;
    }

    /**
     * Whether the store view's store (store group) has no root category of its own: it stores 0.
     *
     * Where the Validator needs to ask the same question about a store view a rule is limited to.
     *
     * @param int $storeId
     * @return bool
     */
    public function hasNoRootOfItsOwn(int $storeId): bool
    {
        $store = $this->storeManager->getStore($storeId);
        $root  = (int) $this->storeManager->getGroup((string) $store->getStoreGroupId())->getRootCategoryId();

        return $root === Category::ROOT_CATEGORY_ID;
    }
}

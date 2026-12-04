<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Automatic;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Reads a product's URL rewrites before a single save hides it or removes it from a website (core
 * deletes them in `catalog_product_save_after`).
 *
 * On `catalog_product_save_before`. Reads the rewrites of the store views the save may remove them
 * from — those of the websites the product leaves, and, when it is Not Visible Individually, the
 * store view saved (or every store view of the product, at All Store Views). Over-reading is safe:
 * CreateProductRules keeps only the paths that are really gone. A new product has no rewrites.
 */
class CaptureProductRewrites implements ObserverInterface
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Read the rewrites the save may remove.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $product   = $observer->getEvent()->getData('product');
        $productId = $product instanceof Product ? (int) $product->getId() : 0;
        if ($productId < 1) {
            return;
        }
        $operation = 'save:' . $productId;
        if (!$this->capture->isActiveAnywhere()) {
            // Before any product read: getStoreIds() can query and caches on the product.
            $this->capture->discard($operation);

            return;
        }

        $storeIds = $this->capture->storeIdsOfWebsites(array_values(array_diff(
            array_map('intval', $product->getOrigData('website_ids') ?? []),
            array_map('intval', $product->getWebsiteIds())
        )));
        if ((int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
            $storeIds = array_merge(
                $storeIds,
                (int) $product->getStoreId() > 0 ? [(int) $product->getStoreId()] : $product->getStoreIds()
            );
        }
        if ($storeIds === []) {
            $this->capture->discard($operation);

            return;
        }
        $this->capture->capture($operation, [$productId], array_values(array_unique($storeIds)));
    }
}

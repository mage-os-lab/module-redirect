<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Automatic;

use Magento\Catalog\Model\Product;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Creates the automatic rules for the URLs a single product save removed, once the save is
 * committed (`catalog_product_save_commit_after`).
 *
 * The other half of CaptureProductRewrites. After the commit rather than in `catalog_product_save_after`:
 * core deletes the rewrites there, in the save's transaction, and a rolled-back save must create
 * nothing.
 */
class CreateProductRules implements ObserverInterface
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Create the rules for what the save removed.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $product   = $observer->getEvent()->getData('product');
        $productId = $product instanceof Product ? (int) $product->getId() : 0;
        if ($productId > 0) {
            $this->capture->flush('save:' . $productId);
        }
    }
}

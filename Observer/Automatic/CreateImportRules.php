<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Automatic;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Creates the automatic rules for the URLs CaptureImportDeletes read, once the import's deletion is
 * committed (`catalog_product_import_bunch_delete_after`).
 *
 * Core's own observer on that event deletes the rewrites, and which of the two runs first is not
 * ours to rely on, so the removal isn't re-checked: the event only fires after the commit that
 * deleted the products.
 */
class CreateImportRules implements ObserverInterface
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Create the rules for the deleted products' URLs.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $this->capture->flush('import', false);
    }
}

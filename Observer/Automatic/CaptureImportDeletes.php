<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Automatic;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Reads the URL rewrites of products an import is deleting, before core removes them.
 *
 * On `catalog_product_import_bunch_delete_commit_before` (it carries `ids_to_delete`): the import's
 * own delete method is protected, so no plugin can reach it, and core deletes the rewrites on
 * `catalog_product_import_bunch_delete_after`. The products themselves are already deleted inside
 * the import's transaction, so their category links are gone: the rules go to the category of a
 * category-path rewrite where there is one, else to the root category and so the fallback.
 */
class CaptureImportDeletes implements ObserverInterface
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Read the rewrites of the products being deleted.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $this->capture->capture('import', $observer->getEvent()->getData('ids_to_delete'));
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Plugin\Automatic;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Keeps a deleted product's URLs as automatic redirect rules.
 *
 * Before: reads the product's URL rewrites, which core deletes on `catalog_product_delete_before`
 * (every product rewrite, 301 history included). After: the deletion is written; creates the
 * rules for the paths that are gone.
 *
 * It sits on the resource model's delete() because every deletion passes there — admin, mass
 * delete, REST and the repository — whereas a model event would miss callers that skip the model.
 * With `removed_products` off in every store view, the before method costs no query.
 *
 * Exactly these two methods (the plugin list is frozen, PLAN-I §6.3).
 */
class ProductResourcePlugin
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Read the product's rewrites before core deletes them.
     *
     * @param ProductResource $subject
     * @param \Magento\Framework\DataObject $object
     * @return null
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function beforeDelete(ProductResource $subject, $object)
    {
        $productId = (int) $object->getId();
        if ($productId > 0) {
            if ($this->capture->isActiveAnywhere()) {
                $this->capture->capture('delete:' . $productId, [$productId]);
            } else {
                $this->capture->discard('delete:' . $productId);
            }
        }

        return null;
    }

    /**
     * Create the rules for the URLs the deletion removed.
     *
     * @param ProductResource $subject
     * @param mixed $result
     * @param \Magento\Framework\DataObject $object
     * @return mixed
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterDelete(ProductResource $subject, $result, $object)
    {
        $productId = (int) $object->getId();
        if ($productId > 0) {
            $this->capture->flush('delete:' . $productId);
        }

        return $result;
    }
}

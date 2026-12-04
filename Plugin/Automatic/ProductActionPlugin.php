<?php

declare(strict_types=1);

namespace MageOS\Redirect\Plugin\Automatic;

use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Visibility;
use MageOS\Redirect\Model\Automatic\RewriteCapture;

/**
 * Keeps product URLs that mass updates remove as automatic redirect rules.
 *
 * updateAttributes(): visibility set to Not Visible Individually — core deletes the rewrites for
 * the action's store view inside the call (at All Store Views it deletes none, so nothing is
 * captured there either). updateWebsites() with type `remove`: core deletes the rewrites of the
 * removed websites' store views in an after plugin of its own. In both, before reads the rewrites
 * and after creates the rules.
 *
 * Exactly these four methods (the plugin list is frozen, PLAN-I §6.3).
 */
class ProductActionPlugin
{
    /**
     * @param RewriteCapture $capture
     */
    public function __construct(
        private readonly RewriteCapture $capture
    ) {
    }

    /**
     * Read the rewrites a visibility change to Not Visible Individually is about to delete.
     *
     * @param Action $subject
     * @param int[] $productIds
     * @param mixed[] $attrData attribute code => value
     * @param int|string $storeId Core passes an int; a request-built call may pass a numeric string
     * @return null
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function beforeUpdateAttributes(Action $subject, $productIds, $attrData, $storeId)
    {
        $visibility = (int) ($attrData['visibility'] ?? 0);
        if ($this->capture->isActiveAnywhere()
            && $visibility === Visibility::VISIBILITY_NOT_VISIBLE
            && (int) $storeId > 0
        ) {
            $this->capture->capture('attributes', $productIds, [(int) $storeId]);
        } else {
            $this->capture->discard('attributes');
        }

        return null;
    }

    /**
     * Create the rules for the URLs the visibility change removed.
     *
     * @param Action $subject
     * @param mixed $result
     * @param int[] $productIds
     * @param mixed[] $attrData attribute code => value
     * @param int $storeId
     * @return mixed
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterUpdateAttributes(Action $subject, $result, $productIds, $attrData, $storeId)
    {
        $this->capture->flush('attributes');

        return $result;
    }

    /**
     * Read the rewrites a website removal is about to delete.
     *
     * @param Action $subject
     * @param int[] $productIds
     * @param int[] $websiteIds
     * @param string $type `add` or `remove`
     * @return null
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function beforeUpdateWebsites(Action $subject, $productIds, $websiteIds, $type)
    {
        if ($type === 'remove' && $websiteIds && $this->capture->isActiveAnywhere()) {
            $this->capture->capture('websites', $productIds, $this->capture->storeIdsOfWebsites($websiteIds));
        } else {
            $this->capture->discard('websites');
        }

        return null;
    }

    /**
     * Create the rules for the URLs the website removal removed.
     *
     * Core deletes the rewrites in its own after plugin, which may run after this one, so the
     * removal isn't re-checked: the paths were read for exactly the removed websites' store views.
     *
     * @param Action $subject
     * @param mixed $result
     * @param int[] $productIds
     * @param int[] $websiteIds
     * @param string $type
     * @return mixed
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterUpdateWebsites(Action $subject, $result, $productIds, $websiteIds, $type)
    {
        if ($type === 'remove') {
            // An `add` captured nothing: flushing would release an entry a failed `remove` left
            // pending in a long-lived process, with no removal check.
            $this->capture->flush('websites', false);
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Seo\Sitemap;

use MageOS\Seo\Api\Sitemap\ItemFilterInterface;
use MageOS\Seo\Api\Sitemap\SitemapItemInterface;

/**
 * Leaves out of the sitemap every item the enricher marked as redirected.
 *
 * Reads what Enricher filed. An item without the mark is kept: the enricher marks only what a rule
 * covers, and says nothing about the rest.
 */
class Filter implements ItemFilterInterface
{
    /**
     * Whether the item belongs in the sitemap: not if an always-apply rule redirects it.
     *
     * @param SitemapItemInterface $item
     * @param int $storeId
     * @return bool
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function isIncluded(SitemapItemInterface $item, int $storeId): bool
    {
        return !(($item->getDataBag()[Enricher::BAG_KEY] ?? null) instanceof Redirected);
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Seo\Sitemap;

use MageOS\Redirect\Model\PathChecker;
use MageOS\Seo\Api\Sitemap\ItemEnricherInterface;
use MageOS\Seo\Api\Sitemap\SitemapItemInterface;

/**
 * Marks the sitemap items an always-apply redirect rule covers, a chunk at a time.
 *
 * A sitemap lists live pages a search engine should index; a URL that redirects is not one, and
 * listing it is a "Page with redirect" report in Search Console. The chunk's URLs go to
 * PathChecker in one call, so a store view without active always-apply rules costs no query, and
 * one with exact rules costs one for the whole chunk, never one per item. Each redirected item
 * gets a Redirected mark under BAG_KEY, for Filter to read.
 *
 * Registered on MageOS_Seo's `Sitemap\Generator`, so it applies only when a Site Map entry uses
 * the "MageOS SEO" generator (docs/seo-integration.md).
 */
class Enricher implements ItemEnricherInterface
{
    /**
     * The data bag key a redirected item is marked under.
     */
    public const BAG_KEY = 'mageos_redirect';

    /**
     * @param PathChecker $pathChecker
     */
    public function __construct(
        private readonly PathChecker $pathChecker
    ) {
    }

    /**
     * Mark the chunk's redirected items, asking PathChecker once for the whole chunk.
     *
     * @param SitemapItemInterface[] $items
     * @param int $storeId
     * @return void
     */
    public function enrich(array $items, int $storeId): void
    {
        $paths = [];
        foreach ($items as $item) {
            $paths[] = (string) $item->getUrl();
        }

        $redirected = array_flip($this->pathChecker->redirected($paths, $storeId));
        if ($redirected === []) {
            return;
        }
        foreach ($items as $item) {
            if (isset($redirected[(string) $item->getUrl()])) {
                $item->updateDataBag(self::BAG_KEY, new Redirected());
            }
        }
    }
}

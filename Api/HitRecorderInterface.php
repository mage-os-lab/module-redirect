<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api;

/**
 * Counts a response served from a redirect rule.
 *
 * Called once per response by whatever serves a rule's answer — the storefront and the GraphQL
 * `route` query — and never by code that only asks (`redirect:test`, Test a URL, the sitemap
 * check). The counts live apart from the rule, so counting never changes a rule or cleans a cache.
 *
 * Counting is switched off per store view by Stores › Configuration › MageOS SEO › Redirects
 * (`mageos_redirect/general/count_hits`). A failure to count is logged and never stops the answer
 * from being served.
 *
 * @api
 */
interface HitRecorderInterface
{
    /**
     * Count one response served from the rule in the store view.
     *
     * @param int $redirectId
     * @param int $storeId The store view that served the response
     * @return void
     */
    public function record(int $redirectId, int $storeId): void;
}

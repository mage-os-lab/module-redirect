<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api;

use MageOS\Redirect\Api\Data\MatchResultInterface;

/**
 * Decides whether a request path in a store view is redirected, and where to.
 *
 * The one matching service: the storefront router and not-found handler, the `redirect:test`
 * command, the admin's Test a URL page and the GraphQL `route` query all ask it, so a path is
 * answered the same way everywhere. It matches; it doesn't count — a caller that serves the answer
 * records it through HitRecorderInterface.
 *
 * It does not look at the HTTP method: a caller decides which requests to ask about (the
 * storefront asks only for GET and HEAD).
 *
 * @api
 */
interface RedirectMatcherInterface
{
    /**
     * Rules that apply whether or not the page exists; checked before Magento's own URL rewrites.
     */
    public const STAGE_ALWAYS = 'always';

    /**
     * Rules that apply only when Magento would answer 404, then the automatic product redirects.
     */
    public const STAGE_NOT_FOUND = 'not_found';

    /**
     * Find the answer for a request path, or null when nothing in that stage applies.
     *
     * @param string $path The request path relative to the store view's base URL, store code
     *                     removed; leading and trailing slashes are ignored
     * @param string $query The query string without `?`, or ''
     * @param int $storeId The store view the request is for
     * @param string $stage STAGE_ALWAYS or STAGE_NOT_FOUND
     * @return \MageOS\Redirect\Api\Data\MatchResultInterface|null
     */
    public function match(string $path, string $query, int $storeId, string $stage): ?MatchResultInterface;
}

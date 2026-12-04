<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\Url\ScopeInterface as UrlScopeInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;

/**
 * Says what the storefront would answer for a URL in a store view, and why — for the
 * `redirect:test` command and the admin's Test a URL page (PLAN-I §6.3).
 *
 * It asks the matcher itself (Matcher::decide()), for both stages, so the explanation is the
 * storefront's own decision step by step, never a second implementation of matching. It counts no
 * hits and remembers nothing.
 *
 * Both stages are reported because only the storefront knows whether Magento has a page at the
 * URL: the always-apply answer applies whatever happens; the not-found answer applies only when
 * Magento would otherwise answer 404.
 *
 * @phpstan-import-type Decision from Matcher
 * @phpstan-type Explanation array{
 *     input: string,
 *     store_id: int,
 *     path: string,
 *     query: string,
 *     outside_store: bool,
 *     always: Decision,
 *     not_found: Decision
 * }
 */
class Explain
{
    /**
     * @param Matcher $matcher The module's matcher, whose steps are reported
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Matcher $matcher,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Explain how a URL is answered in a store view.
     *
     * @param string $url A full URL, or a path relative to the store view's base URL (a leading `/`
     *                    is fine); with or without a query string; a fragment is ignored
     * @param int $storeId
     * @return array<string, mixed>
     * @phpstan-return Explanation
     */
    public function explain(string $url, int $storeId): array
    {
        $input    = trim($url);
        $relative = explode('#', $input, 2)[0];
        $outside  = false;
        if (preg_match('#^https?://#i', $relative) === 1) {
            $underStore = $this->relativeToStore($relative, $storeId);
            $outside    = $underStore === null;
            $relative   = $underStore ?? (string) preg_replace('#^https?://[^/?]*#i', '', $relative);
        }
        [$path, $query] = array_pad(explode('?', $relative, 2), 2, '');
        $path           = ltrim($path, '/');

        return [
            'input'         => $input,
            'store_id'      => $storeId,
            'path'          => $path,
            'query'         => $query,
            'outside_store' => $outside,
            'always'        => $this->matcher->decide(
                $path,
                $query,
                $storeId,
                RedirectMatcherInterface::STAGE_ALWAYS
            ),
            'not_found'     => $this->matcher->decide(
                $path,
                $query,
                $storeId,
                RedirectMatcherInterface::STAGE_NOT_FOUND
            ),
        ];
    }

    /**
     * The part of a full URL after the store view's base link URL, secure or not.
     *
     * Null when the URL isn't under it.
     *
     * @param string $url
     * @param int $storeId
     * @return string|null
     */
    private function relativeToStore(string $url, int $storeId): ?string
    {
        $store = $this->storeManager->getStore($storeId);
        if (!$store instanceof UrlScopeInterface) {
            return null;
        }
        foreach ([true, false] as $secure) {
            $base = rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure), '/');
            if (strncasecmp($url, $base, \strlen($base)) !== 0) {
                continue;
            }
            $rest = substr($url, \strlen($base));
            if ($rest === '' || \in_array($rest[0], ['/', '?'], true)) {
                return $rest;
            }
        }

        return null;
    }
}

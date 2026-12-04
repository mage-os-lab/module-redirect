<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\MatchResult;

/**
 * What an automatic redirect answers when it has no category to go to (PLAN-I §6.8).
 *
 * Per the store view's `automatic/fallback`: the home page (the default, D3: it always exists, so
 * the visitor never meets a dead end), a 410 "gone", a plain 404 (no answer, so the request falls
 * through to Magento's own), or a custom URL (empty: a plain 404).
 *
 * The location is not yet guarded: the matcher passes it through SafeLocation and the query merge,
 * as for every automatic answer.
 */
class Fallback
{
    /**
     * @param Config $config
     * @param StoreRootCategory $storeRootCategory
     */
    public function __construct(
        private readonly Config $config,
        private readonly StoreRootCategory $storeRootCategory
    ) {
    }

    /**
     * Whether a category is the store view's root category.
     *
     * An automatic rule aimed at it is the expected result for a product with no reachable category
     * (RewriteCapture): the root has no page, so the fallback answers, and the matcher must not log
     * that as a fault. Answered from the loaded store and group, with no query. A group whose root
     * is core's 0 has the tree root (1) as its root, as StoreRootCategory explains; category 0 is that
     * root there, and is no store view's root anywhere else.
     *
     * @param int $categoryId
     * @param int $storeId
     * @return bool
     */
    public function isStoreRoot(int $categoryId, int $storeId): bool
    {
        return $this->storeRootCategory->resolveTarget($categoryId, $storeId)
            === $this->storeRootCategory->idFor($storeId);
    }

    /**
     * The fallback answer for a store view, or null for a plain 404.
     *
     * When the automatic status code is 410 every automatic answer is "410 Gone" with no location,
     * whatever the fallback setting: the merchant chose "gone" for everything automatic, and a
     * fallback that redirected or fell through to a 404 would contradict it. Same shape as the
     * matcher's answer for a 410 rule.
     *
     * @param int $storeId
     * @param int|null $redirectId The automatic rule being answered for, so its hit is counted; null
     *                             for the disabled-product redirect, which has no rule
     * @param int $statusCode The redirect status code to use when the fallback redirects
     * @return MatchResultInterface|null
     */
    public function answer(int $storeId, ?int $redirectId, int $statusCode): ?MatchResultInterface
    {
        $stage = RedirectMatcherInterface::STAGE_NOT_FOUND;
        if ($statusCode === MatchResult::GONE) {
            return new MatchResult($redirectId, $stage, MatchResult::GONE, null, true);
        }

        switch ($this->config->getFallback($storeId)) {
            case Config::FALLBACK_GONE:
                return new MatchResult($redirectId, $stage, MatchResult::GONE, null, true);
            case Config::FALLBACK_URL:
                $url = $this->config->getFallbackUrl($storeId);

                return $url === '' ? null : new MatchResult($redirectId, $stage, $statusCode, $url, true);
            case Config::FALLBACK_NOT_FOUND:
                return null;
            default:
                return new MatchResult($redirectId, $stage, $statusCode, '/', true);
        }
    }
}

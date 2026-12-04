<?php

declare(strict_types=1);

namespace MageOS\Redirect\Plugin\Seo;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\PathChecker;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;

/**
 * Removes redirected URLs from MageOS_Seo's hreflang alternates, in the page head and the sitemap.
 *
 * An alternate that redirects is a dead end for a search engine, which then discards the whole
 * hreflang set as inconsistent. Each store view's entry is dropped when an active always-apply rule
 * redirects its path; if that is the current store's own entry, Seo's ResolverPool drops the set,
 * which is right, because the page's own URL redirects.
 *
 * UrlRewriteFetcher is not part of Seo's API (PLAN-I D16); UrlRewriteFetcherContractTest fails if
 * its public methods change, so a Seo release cannot silently stop this filter. The plugin list is
 * frozen: these four methods are the whole of it.
 *
 * PathChecker is asked once per store view in the result, across every entity or group of a batch
 * call, and costs no query for a store view without active always-apply rules, so a result nothing
 * redirects comes back unchanged. The cost per call is a cache read per store view present, with no
 * query unless a store view has always-apply rules.
 *
 * A store ID that the store manager no longer knows is a deleted store view whose rewrites stayed
 * behind (core's url_rewrite has no foreign key to store). It has no redirects: its entries are
 * kept as Seo produced them, and a warning, at most hourly per store ID, names it. Which store IDs
 * exist is decided once per call and kept nowhere. Return shapes are kept: an entity or group left with no store
 * view is dropped, as Seo itself omits one without a published rewrite.
 */
class UrlRewriteFetcherPlugin
{
    /**
     * @param PathChecker $pathChecker
     * @param StoreManagerInterface $storeManager Tells which store IDs in a result still exist
     * @param Throttle $throttle Logs an orphaned store ID once an hour, not once per page or file
     */
    public function __construct(
        private readonly PathChecker $pathChecker,
        private readonly StoreManagerInterface $storeManager,
        private readonly Throttle $throttle
    ) {
    }

    /**
     * Drop the redirected store views from one entity's paths.
     *
     * @param UrlRewriteFetcher $subject
     * @param string[] $result store ID => request path
     * @param string $entityType
     * @param int $entityId
     * @return string[]
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterFetchForEntity(
        UrlRewriteFetcher $subject,
        array $result,
        string $entityType,
        int $entityId
    ): array {
        return $this->filterOne($result);
    }

    /**
     * Drop the redirected store views from one CMS translation group's paths.
     *
     * @param UrlRewriteFetcher $subject
     * @param string[] $result store ID => request path
     * @param string $group
     * @return string[]
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterFetchForCmsGroup(UrlRewriteFetcher $subject, array $result, string $group): array
    {
        return $this->filterOne($result);
    }

    /**
     * Drop the redirected store views from several entities' paths.
     *
     * @param UrlRewriteFetcher $subject
     * @param string[][] $result entity ID => (store ID => request path)
     * @param string $entityType
     * @param int[] $entityIds
     * @return string[][]
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterFetchForEntities(
        UrlRewriteFetcher $subject,
        array $result,
        string $entityType,
        array $entityIds
    ): array {
        return $this->filterMany($result);
    }

    /**
     * Drop the redirected store views from several CMS translation groups' paths.
     *
     * @param UrlRewriteFetcher $subject
     * @param string[][] $result group => (store ID => request path)
     * @param string[] $groups
     * @return string[][]
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterFetchForCmsGroups(UrlRewriteFetcher $subject, array $result, array $groups): array
    {
        return $this->filterMany($result);
    }

    /**
     * One set of store ID => path entries, without the redirected ones.
     *
     * @param string[] $paths store ID => request path
     * @return string[]
     */
    private function filterOne(array $paths): array
    {
        return $this->filterMany([$paths])[0] ?? [];
    }

    /**
     * Several sets of store ID => path entries, without the redirected ones.
     *
     * Each store view is checked once, with every set's path for it. A set left empty is dropped.
     *
     * @param string[][] $sets key => (store ID => request path)
     * @return string[][]
     */
    private function filterMany(array $sets): array
    {
        $byStore = [];
        foreach ($sets as $paths) {
            foreach ($paths as $storeId => $path) {
                $byStore[$storeId][] = $path;
            }
        }

        $known      = $byStore === [] ? [] : $this->storeManager->getStores(true);
        $redirected = [];
        foreach ($byStore as $storeId => $paths) {
            if (!isset($known[$storeId])) {
                // Core's url_rewrite has no foreign key to store, so a deleted store view's rewrites
                // can stay behind and Seo returns them. Asking about it would throw, so it has no
                // redirects here; Seo's own output for it is kept.
                $this->throttle->warning(
                    'seo_orphaned_store_' . $storeId,
                    \sprintf(
                        'MageOS_Redirect: orphaned URL rewrites for deleted store ID %d; Seo\'s output kept.',
                        $storeId
                    ),
                    ['store_id' => $storeId]
                );
                continue;
            }
            $found = $this->pathChecker->redirected($paths, (int) $storeId);
            if ($found !== []) {
                $redirected[$storeId] = array_flip($found);
            }
        }
        if ($redirected === []) {
            return $sets;
        }

        $kept = [];
        foreach ($sets as $key => $paths) {
            foreach ($paths as $storeId => $path) {
                if (isset($redirected[$storeId][$path])) {
                    unset($paths[$storeId]);
                }
            }
            if ($paths !== []) {
                $kept[$key] = $paths;
            }
        }

        return $kept;
    }
}

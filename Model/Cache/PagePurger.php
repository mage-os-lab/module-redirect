<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Cache;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Cms\Model\Page;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Controller\Adminhtml\Url\Rewrite;
use MageOS\Redirect\Model\RulesChange;
use Psr\Log\LoggerInterface;

/**
 * Purges the cached pages a rule change has started redirecting.
 *
 * The page cache answers before any router runs, so a page cached before an always-apply rule
 * appeared over its URL would keep being served instead of the redirect. Only that case purges:
 * an active always-apply rule that now covers a URL it didn't (created, activated, moved to a new
 * path or store view, or switched from not-found-only). Nothing else needs it — redirects and 410s
 * are never cached, and not-found-only rules only answer 404s, which the page cache doesn't store
 * (PLAN-I F6).
 *
 * A page is purged by its entity's cache tag (`cat_p_<id>`, `cat_c_<id>`, `cms_p_<id>`), found
 * through core's URL rewrites: an exact rule by its path, a pattern by its literal prefix, at most
 * ENTITY_CAP entities per pattern. Beyond that the purge stops, and the log and the admin inbox say
 * so. The tags go out through `clean_cache_by_tags`, so Varnish purges too, and cached GraphQL
 * `route` answers for those entities with it. docs/page-cache.md lists what can't be purged.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class PagePurger
{
    /**
     * The most entities one pattern purges.
     */
    public const ENTITY_CAP = 500;

    /**
     * Each URL rewrite entity type's cache tag prefix.
     */
    private const TAG_PREFIXES = [
        Rewrite::ENTITY_TYPE_PRODUCT  => Product::CACHE_TAG,
        Rewrite::ENTITY_TYPE_CATEGORY => Category::CACHE_TAG,
        Rewrite::ENTITY_TYPE_CMS_PAGE => Page::CACHE_TAG,
    ];

    /**
     * Patterns listed by name in the admin notice; the rest are counted.
     */
    private const LISTED = 5;

    /**
     * @param StoreManagerInterface $storeManager
     * @param RewriteEntities $rewriteEntities
     * @param TagCleaner $tagCleaner
     * @param NotifierInterface $notifier
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly RewriteEntities $rewriteEntities,
        private readonly TagCleaner $tagCleaner,
        private readonly NotifierInterface $notifier,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Purge the cached pages the change has started redirecting.
     *
     * @param RulesChange $change
     * @return void
     */
    public function purge(RulesChange $change): void
    {
        $exactPaths = [];
        $patterns   = [];
        foreach ($change->getChanges() as $entry) {
            $after    = $entry['after'];
            $storeIds = $this->newlyRedirectedStores($entry['before'], $after);
            if ($after === null || $storeIds === []) {
                continue;
            }
            if ($after['is_wildcard']) {
                $patterns[] = [
                    'path'   => $after['request_path'],
                    'prefix' => $after['literal_prefix'],
                    'stores' => $storeIds,
                ];
                continue;
            }
            $path = $this->withoutQuery($after['request_path']);
            foreach ($storeIds as $storeId) {
                $exactPaths[$storeId][$path] = true;
            }
        }

        $entities = [];
        foreach ($exactPaths as $storeId => $paths) {
            $entities += $this->rewriteEntities->forPaths(array_map('strval', array_keys($paths)), $storeId);
        }
        $capped     = [];
        $unnarrowed = [];
        foreach ($patterns as $pattern) {
            if ($this->withoutQuery($pattern['prefix']) === '') {
                // Nothing to narrow the search by (`*.php`, `*/old`): every page would match, and
                // an arbitrary 500 of them is no purge. Refreshing Page Cache is the way.
                $unnarrowed[] = $pattern['path'];
                continue;
            }
            $found = $this->rewriteEntities->forPrefix(
                $this->withoutQuery($pattern['prefix']),
                $pattern['stores'],
                self::ENTITY_CAP + 1
            );
            if (\count($found) > self::ENTITY_CAP) {
                $found    = \array_slice($found, 0, self::ENTITY_CAP, true);
                $capped[] = $pattern['path'];
            }
            $entities += $found;
        }

        $tags = $this->tags($entities);
        if ($tags !== []) {
            $this->tagCleaner->clean($tags);
        }
        if ($capped !== []) {
            $this->reportCapped($capped);
        }
        if ($unnarrowed !== []) {
            $this->reportUnnarrowed($unnarrowed);
        }
    }

    /**
     * The store views in which a rule change has started redirecting the rule's path.
     *
     * None unless the rule is now an active always-apply rule. If it already was, over the same
     * path, only store views it has gained count: its other URLs were redirected all along, so
     * nothing can be cached under them. A store ID of 0 means every store view.
     *
     * @param mixed[]|null $before
     * @param mixed[]|null $after
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState|null $after
     * @return int[]
     */
    private function newlyRedirectedStores(?array $before, ?array $after): array
    {
        if (!$this->servesAlways($after)) {
            return [];
        }
        $storeIds = $this->storeViews($after['store_ids']);
        if ($this->servesAlways($before) && $before['request_path'] === $after['request_path']) {
            $storeIds = array_values(array_diff($storeIds, $this->storeViews($before['store_ids'])));
        }

        return $storeIds;
    }

    /**
     * Whether a rule state is an active always-apply rule.
     *
     * @param mixed[]|null $state
     * @phpstan-param RuleState|null $state
     * @return bool
     * @phpstan-assert-if-true RuleState $state
     */
    private function servesAlways(?array $state): bool
    {
        return $state !== null && $state['is_active'] && !$state['not_found_only'];
    }

    /**
     * A rule's store views, with 0 (all store views) expanded to every storefront store view.
     *
     * @param int[] $storeIds
     * @return int[]
     */
    private function storeViews(array $storeIds): array
    {
        $storeIds = array_map('intval', $storeIds);
        if (\in_array(0, $storeIds, true)) {
            $storeIds = [];
            foreach ($this->storeManager->getStores() as $store) {
                $storeIds[] = (int) $store->getId();
            }
        }
        $storeIds = array_values(array_unique($storeIds));
        sort($storeIds);

        return $storeIds;
    }

    /**
     * A rule path without its `?query` part.
     *
     * URL rewrites are stored without one, and a page cached with a query is purged with its
     * entity.
     *
     * @param string $path
     * @return string
     */
    private function withoutQuery(string $path): string
    {
        $queryAt = strpos($path, '?');

        return $queryAt === false ? $path : substr($path, 0, $queryAt);
    }

    /**
     * The cache tags of the entities' pages.
     *
     * @param mixed[] $entities
     * @phpstan-param array<string, array{type: string, id: int}> $entities
     * @return string[]
     */
    private function tags(array $entities): array
    {
        $tags = [];
        foreach ($entities as $entity) {
            $prefix = self::TAG_PREFIXES[$entity['type']] ?? null;
            if ($prefix !== null) {
                $tags[] = $prefix . '_' . $entity['id'];
            }
        }

        return $tags;
    }

    /**
     * Say in the log and the admin inbox that some patterns' pages were not all purged.
     *
     * Those pages keep being served from the page cache until their cached copy expires or the page
     * cache is refreshed. A failure to add the inbox message is logged: the rules are saved either
     * way, and the warning is in the log.
     *
     * @param string[] $patterns
     * @return void
     */
    private function reportCapped(array $patterns): void
    {
        $this->logger->warning(
            \sprintf(
                'MageOS_Redirect: %d redirect pattern(s) cover more than %d cached pages each; only %d of each '
                . 'were purged from the page cache.',
                \count($patterns),
                self::ENTITY_CAP,
                self::ENTITY_CAP
            ),
            ['patterns' => $patterns]
        );

        $this->notify(
            (string) __(
                'The redirect rules %1 each cover more than %2 product, category and CMS pages, so only '
                . '%2 of each were cleared from the page cache. The others start redirecting by themselves '
                . 'when their cached copy expires. To redirect them now, refresh Page Cache under System > '
                . 'Cache Management.',
                $this->named($patterns),
                self::ENTITY_CAP
            )
        );
    }

    /**
     * Say in the log and the admin inbox that some patterns purged nothing, having no literal start.
     *
     * A pattern like `*.php` has nothing to look its pages up by, so no cached page is purged for
     * it at all; refreshing Page Cache is the way to make them redirect now.
     *
     * @param string[] $patterns
     * @return void
     */
    private function reportUnnarrowed(array $patterns): void
    {
        $this->logger->warning(
            \sprintf(
                'MageOS_Redirect: %d redirect pattern(s) start with a "*", so no cached page could be looked up '
                . 'for them and none was purged from the page cache.',
                \count($patterns)
            ),
            ['patterns' => $patterns]
        );

        $this->notify(
            (string) __(
                'The redirect rules %1 start with a wildcard, so no cached page could be found for them and none '
                . 'was cleared from the page cache. Their pages start redirecting by themselves when their '
                . 'cached copy expires. To redirect them now, refresh Page Cache under System > Cache '
                . 'Management.',
                $this->named($patterns)
            )
        );
    }

    /**
     * The patterns' names for a notice: the first few, then a count of the rest.
     *
     * @param string[] $patterns
     * @return string
     */
    private function named(array $patterns): string
    {
        $names = implode(', ', \array_slice($patterns, 0, self::LISTED));
        if (\count($patterns) > self::LISTED) {
            $names .= ' ' . (string) __('and %1 more', \count($patterns) - self::LISTED);
        }

        return $names;
    }

    /**
     * Add the "some pages were not cleared" notice to the admin inbox.
     *
     * @param string $description
     * @return void
     */
    private function notify(string $description): void
    {
        try {
            $this->notifier->addNotice(
                (string) __('Some cached pages were not cleared for new redirects'),
                $description
            );
        } catch (\Exception $e) {
            $this->logger->error(
                'MageOS_Redirect: could not add the page cache notice to the admin inbox: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}

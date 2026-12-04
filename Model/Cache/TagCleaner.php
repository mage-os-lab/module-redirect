<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Cache;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;

/**
 * Purges the cached pages carrying given tags, the way core does.
 *
 * A fresh CacheContext holding only the tags — so nothing registered elsewhere in the request goes
 * with it — dispatched as `clean_cache_by_tags`, which the built-in page cache, core's Varnish purge
 * and CDN modules all observe (MageOS_Seo's Model\PageCache\CacheTagCleaner does the same). What to
 * purge is PagePurger's business; this is only how.
 */
class TagCleaner
{
    /**
     * @param CacheContextFactory $cacheContextFactory
     * @param EventManagerInterface $eventManager
     */
    public function __construct(
        private readonly CacheContextFactory $cacheContextFactory,
        private readonly EventManagerInterface $eventManager
    ) {
    }

    /**
     * Purge the pages carrying any of the tags; nothing is dispatched for none.
     *
     * @param string[] $tags
     * @return void
     */
    public function clean(array $tags): void
    {
        if ($tags === []) {
            return;
        }
        $cacheContext = $this->cacheContextFactory->create();
        $cacheContext->registerTags($tags);
        $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $cacheContext]);
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Cache\Type;

use Magento\Framework\App\Cache\Type\FrontendPool;
use Magento\Framework\Cache\Frontend\Decorator\TagScope;

/**
 * The "Redirect Rules" cache type: compiled wildcard patterns and per-store rule counts.
 *
 * Its own type, so a merchant sees it in Cache Management and can flush it alone, and so cleaning
 * it never touches the page cache. Every entry carries CACHE_TAG; a rule change cleans the tag.
 */
class RedirectRules extends TagScope
{
    public const TYPE_IDENTIFIER = 'mageos_redirect';

    public const CACHE_TAG = 'MAGEOS_REDIRECT_RULES';

    /**
     * The key of the generation token: a random string written right after every clean.
     *
     * A build that read the database before a clean must not save its entry after it, so the index
     * saves only if the token it read before building is still the current one.
     */
    public const GENERATION_KEY = 'mageos_redirect_generation';

    /**
     * @param FrontendPool $cacheFrontendPool
     */
    public function __construct(FrontendPool $cacheFrontendPool)
    {
        parent::__construct($cacheFrontendPool->get(self::TYPE_IDENTIFIER), self::CACHE_TAG);
    }
}

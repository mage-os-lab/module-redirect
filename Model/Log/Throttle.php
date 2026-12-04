<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Log;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;

/**
 * Logs a problem with a redirect rule at most once an hour per rule (PLAN-I §6.4 steps 6 and 7).
 *
 * A rule whose target is switched off, or whose location the guard refuses, is skipped on every
 * request that reaches it until someone fixes it: once an hour is enough to find it, and once per
 * request would bury everything else in the log.
 *
 * The "already logged" marks live in the application cache, not the Redirect Rules cache type, so
 * they hold even when that type is disabled. A cache that can't be read or written never stops the
 * warning from being logged.
 */
class Throttle
{
    /**
     * Seconds between two entries for the same rule.
     */
    public const INTERVAL = 3600;

    /**
     * Tag on every mark, so they can be cleaned together.
     */
    public const CACHE_TAG = 'MAGEOS_REDIRECT_LOG';

    /**
     * @param CacheInterface $cache Remembers which rules were logged lately
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Log a warning about a rule, unless the same rule was logged within the interval.
     *
     * @param int|string $redirectId A rule's ID, or a fixed name for something that isn't tied to
     *                               one rule, such as a request that isn't valid UTF-8
     * @param string $message
     * @param mixed[] $context
     * @return void
     */
    public function warning(int|string $redirectId, string $message, array $context = []): void
    {
        if (!$this->loggedLately('mageos_redirect_log_' . $redirectId)) {
            $this->logger->warning($message, (\is_int($redirectId) ? ['redirect_id' => $redirectId] : []) + $context);
        }
    }

    /**
     * Log a critical failure about a rule, at most once an hour per rule.
     *
     * Its own mark, so a warning about a rule never hides a critical one. For a failure that repeats
     * on every request that reaches the rule, such as a hit that can't be written (PLAN-I §6.11).
     *
     * @param int|string $redirectId As warning()
     * @param string $message
     * @param mixed[] $context
     * @return void
     */
    public function critical(int|string $redirectId, string $message, array $context = []): void
    {
        if (!$this->loggedLately('mageos_redirect_log_critical_' . $redirectId)) {
            $this->logger->critical($message, (\is_int($redirectId) ? ['redirect_id' => $redirectId] : []) + $context);
        }
    }

    /**
     * Whether the mark was set within the interval; if not, set it now.
     *
     * @param string $key
     * @return bool
     */
    private function loggedLately(string $key): bool
    {
        try {
            if ($this->cache->load($key) !== false) {
                return true;
            }
            $this->cache->save('1', $key, [self::CACHE_TAG], self::INTERVAL);
        } catch (\Exception) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock.DetectedCatch -- log it anyway
        }

        return false;
    }
}

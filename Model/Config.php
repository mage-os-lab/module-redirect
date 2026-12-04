<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Log\Throttle;

/**
 * The module's settings, per store view, under Stores › Configuration (section `mageos_redirect`).
 *
 * One typed accessor per setting, so no class reads a config path of its own. It keeps no state:
 * ScopeConfig already caches, and a long-lived worker must see a changed setting on its next
 * request.
 */
class Config
{
    public const XML_PATH_ENABLED                   = 'mageos_redirect/general/enabled';
    public const XML_PATH_CASE_SENSITIVE            = 'mageos_redirect/general/case_sensitive';
    public const XML_PATH_KEEP_QUERY                = 'mageos_redirect/general/keep_query';
    public const XML_PATH_COUNT_HITS                = 'mageos_redirect/general/count_hits';
    public const XML_PATH_AUTOMATIC_DISABLED        = 'mageos_redirect/automatic/disabled_products';
    public const XML_PATH_AUTOMATIC_REMOVED         = 'mageos_redirect/automatic/removed_products';
    public const XML_PATH_AUTOMATIC_REDIRECT_TYPE   = 'mageos_redirect/automatic/redirect_type';
    public const XML_PATH_AUTOMATIC_FALLBACK        = 'mageos_redirect/automatic/fallback';
    public const XML_PATH_AUTOMATIC_FALLBACK_URL    = 'mageos_redirect/automatic/fallback_url';
    public const XML_PATH_AUTOMATIC_LIFETIME_DAYS   = 'mageos_redirect/automatic/lifetime_days';

    /**
     * Fallbacks for an automatic redirect whose category is gone or inactive.
     */
    public const FALLBACK_HOME      = 'home';
    public const FALLBACK_GONE      = '410';
    public const FALLBACK_NOT_FOUND = '404';
    public const FALLBACK_URL       = 'url';

    /**
     * The status codes the admin select offers for automatic redirects, and the backend model accepts.
     *
     * Narrower than the codes read back: getAutomaticRedirectType() also honors 410 when it is
     * stored by hand, as it is one of RedirectInterface::REDIRECT_TYPES.
     */
    public const AUTOMATIC_REDIRECT_TYPES = [301, 302, 307, 308];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Throttle $throttle Reports a stored value the code doesn't know, once an hour per setting
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Throttle $throttle
    ) {
    }

    /**
     * Whether redirects are served in the store view at all.
     *
     * Off means no rule matches and no query runs.
     *
     * @param int $storeId
     * @return bool
     */
    public function isEnabled(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_ENABLED, $storeId);
    }

    /**
     * Whether request paths are compared byte for byte; by default `Old-Page` matches `old-page`.
     *
     * @param int $storeId
     * @return bool
     */
    public function isCaseSensitive(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_CASE_SENSITIVE, $storeId);
    }

    /**
     * Whether the request's query string is carried over to the target.
     *
     * @param int $storeId
     * @return bool
     */
    public function isQueryKept(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_KEEP_QUERY, $storeId);
    }

    /**
     * Whether served rules are counted.
     *
     * @param int $storeId
     * @return bool
     */
    public function isHitCountingEnabled(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_COUNT_HITS, $storeId);
    }

    /**
     * Whether a disabled or hidden product's URL redirects to its category.
     *
     * @param int $storeId
     * @return bool
     */
    public function isDisabledProductRedirectEnabled(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_AUTOMATIC_DISABLED, $storeId);
    }

    /**
     * Whether a deleted, hidden or unassigned product's URLs are kept as automatic rules.
     *
     * @param int $storeId
     * @return bool
     */
    public function isRemovedProductRedirectEnabled(int $storeId): bool
    {
        return $this->flag(self::XML_PATH_AUTOMATIC_REMOVED, $storeId);
    }

    /**
     * The status code automatic redirects use, or null when the stored one is not a status code.
     *
     * Unset or empty is the default, 301. Any status code the module can answer with
     * (RedirectInterface::REDIRECT_TYPES, 410 included) is used as it is: the admin select offers
     * only the redirects, but a value written to a config file or the database by hand is a valid
     * choice if it is one of those. Anything else (`999`, `abc`, `303`) is a misconfiguration, and
     * null means "ignore": no automatic answer and no automatic rule is made, rather than a guessed
     * 301. It is reported through the throttle.
     *
     * @param int $storeId
     * @return int|null
     */
    public function getAutomaticRedirectType(int $storeId): ?int
    {
        $stored = $this->value(self::XML_PATH_AUTOMATIC_REDIRECT_TYPE, $storeId);
        if ($stored === '') {
            return 301;
        }
        $isCode = preg_match('/^[0-9]{3}$/', $stored) === 1;
        if ($isCode && \in_array((int) $stored, RedirectInterface::REDIRECT_TYPES, true)) {
            return (int) $stored;
        }
        $this->reportUnknown(self::XML_PATH_AUTOMATIC_REDIRECT_TYPE, $storeId, $stored, 'ignored');

        return null;
    }

    /**
     * Where an automatic redirect goes when its category is gone or inactive.
     *
     * One of the FALLBACK_* constants; an unknown stored value reads as the home page, the default.
     *
     * @param int $storeId
     * @return string
     */
    public function getFallback(int $storeId): string
    {
        $fallback = $this->value(self::XML_PATH_AUTOMATIC_FALLBACK, $storeId);
        $known    = [self::FALLBACK_HOME, self::FALLBACK_GONE, self::FALLBACK_NOT_FOUND, self::FALLBACK_URL];

        if (\in_array($fallback, $known, true)) {
            return $fallback;
        }
        $this->reportUnknown(self::XML_PATH_AUTOMATIC_FALLBACK, $storeId, $fallback, self::FALLBACK_HOME);

        return self::FALLBACK_HOME;
    }

    /**
     * The custom fallback URL or path, for FALLBACK_URL; '' when not set.
     *
     * @param int $storeId
     * @return string
     */
    public function getFallbackUrl(int $storeId): string
    {
        return trim($this->value(self::XML_PATH_AUTOMATIC_FALLBACK_URL, $storeId));
    }

    /**
     * How many days an automatic rule lives before the expiry job deactivates it; null = for ever.
     *
     * @param int $storeId
     * @return int|null
     */
    public function getAutomaticLifetimeDays(int $storeId): ?int
    {
        $days = (int) $this->value(self::XML_PATH_AUTOMATIC_LIFETIME_DAYS, $storeId);

        return $days > 0 ? $days : null;
    }

    /**
     * Read a yes/no setting for a store view.
     *
     * @param string $path
     * @param int $storeId
     * @return bool
     */
    private function flag(string $path, int $storeId): bool
    {
        return $this->scopeConfig->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Log a stored value the code doesn't know, at most once an hour per setting.
     *
     * The admin selects can't store one; `config:set`, a config file or a direct DB write can. The
     * default is still used, so the storefront keeps working, but the misconfiguration is no longer
     * silent. An empty value is an unset setting, not an unknown one. The path, store view and value
     * go in the context, not the message, so a stored value can't shape the log line.
     *
     * @param string $path
     * @param int $storeId
     * @param string $stored
     * @param string $default What the code answers instead
     * @return void
     */
    private function reportUnknown(string $path, int $storeId, string $stored, string $default): void
    {
        if ($stored === '') {
            return;
        }
        $this->throttle->warning(
            'config_' . $path,
            'MageOS_Redirect: a setting holds a value it does not know; the default is used instead.',
            ['path' => $path, 'store_id' => $storeId, 'value' => $stored, 'default' => $default]
        );
    }

    /**
     * Read a setting for a store view as a string ('' when unset).
     *
     * @param string $path
     * @param int $storeId
     * @return string
     */
    private function value(string $path, int $storeId): string
    {
        return (string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}

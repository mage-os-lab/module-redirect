<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Target;

use Magento\Framework\Url\ScopeInterface as UrlScopeInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The open-redirect guard: the last step a location passes before it is sent (PLAN-I §6.4 step 7).
 *
 * - **Relative** (no scheme): leading `/` and `\` are removed and the store view's base link URL
 *   is put in front, so the host is always the store's. `//evil.example`, `/\evil.example` and
 *   `\\evil.example` all land on the store's own host, as a path.
 * - **Absolute**: only `http` and `https`, with a host, and with no user name or password in front
 *   of it; the host and port must be the ones written in the rule's target. A capture can't move
 *   the host (Resolver encodes `:`, `@` and `\` in captures), and the validator refuses `$n` in a
 *   scheme or host; this check holds even if both were bypassed. `javascript:`, `data:` and the
 *   like are refused.
 * - **Control characters** anywhere (CR and LF included): refused, so no location can split the
 *   response's headers.
 *
 * A refused location makes the rule not match; the matcher logs it and goes on to the next rule.
 */
class SafeLocation
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param UrlParts $urlParts The scheme and host check the validator shares
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlParts $urlParts
    ) {
    }

    /**
     * The absolute URL to send, or null when the location must not be sent.
     *
     * @param string $location From Resolver: relative to the store view's base URL, or absolute
     * @param int $storeId
     * @param string|null $writtenTarget The target as written in the rule, when it is a URL or path:
     *                                   an absolute location must keep its host. Null for an entity
     *                                   target, whose location the rule didn't write.
     * @return string|null
     */
    public function secure(string $location, int $storeId, ?string $writtenTarget = null): ?string
    {
        if ($this->hasControlCharacters($location)) {
            return null;
        }
        $location = trim($location, ' ');
        $template = $writtenTarget === null ? $location : trim($writtenTarget, ' ');

        if ($this->urlParts->scheme($template) === null) {
            // Written relative, so it stays relative whatever the captures held.
            return $this->urlParts->scheme($location) !== null
                ? null
                : $this->baseUrl($storeId) . ltrim($location, '/\\');
        }

        $authority = $this->urlParts->authority($location);

        return $authority !== null && $authority === $this->urlParts->authority($template) ? $location : null;
    }

    /**
     * What follows the store view's base URL in an absolute location, without its fragment.
     *
     * Null for a location outside the base URL. For the matcher's loop guard, which has to know whether a
     * redirect's location is the request's own URL: the request is relative to this base, so only a
     * location under it can be that URL.
     *
     * @param string $location An absolute URL as secure() returned it
     * @param int $storeId
     * @return string|null Path and query, as written
     */
    public function relativeToBase(string $location, int $storeId): ?string
    {
        $base = $this->baseUrl($storeId);
        if (!str_starts_with($location, $base)) {
            return null;
        }
        $rest = substr($location, \strlen($base));
        $hash = strpos($rest, '#');

        return $hash === false ? $rest : substr($rest, 0, $hash);
    }

    /**
     * Whether a string holds a C0 control character or DEL.
     *
     * @param string $value
     * @return bool
     */
    public function hasControlCharacters(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    /**
     * The store view's base link URL, with a trailing `/`.
     *
     * In the scheme the store view is configured for, not the current request's, which is plain
     * http under the CLI.
     *
     * @param int $storeId
     * @throws \LogicException
     * @return string
     */
    private function baseUrl(int $storeId): string
    {
        $store = $this->storeManager->getStore($storeId);
        if (!$store instanceof UrlScopeInterface) {
            throw new \LogicException(\sprintf('Store view %d has no URLs to redirect to.', $storeId));
        }

        return rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isUrlSecure()), '/') . '/';
    }
}

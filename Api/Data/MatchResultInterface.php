<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api\Data;

/**
 * What a request path should be answered with: a redirect to a location, or 410.
 *
 * Returned by RedirectMatcherInterface::match(). The location is absolute and has already passed
 * the open-redirect guard, so a caller sends it as it is.
 *
 * @api
 */
interface MatchResultInterface
{
    /**
     * The rule that matched.
     *
     * Null when the automatic redirect for a disabled product answered: no rule is stored for those.
     *
     * @return int|null
     */
    public function getRedirectId(): ?int;

    /**
     * The stage that matched: RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND.
     *
     * @return string
     */
    public function getStage(): string;

    /**
     * The status code to answer with: 301, 302, 307, 308 or 410.
     *
     * 303 also, for a rule written into the database by hand, which sends visitors to the store's home page.
     *
     * @return int
     */
    public function getStatusCode(): int;

    /**
     * The absolute URL to redirect to; null when the status code is 410.
     *
     * @return string|null
     */
    public function getLocation(): ?string;

    /**
     * Whether the answer comes from an automatic redirect rather than a rule a person made.
     *
     * Automatic: a stored automatic rule, or the disabled-product redirect.
     *
     * @return bool
     */
    public function isAutomatic(): bool;
}

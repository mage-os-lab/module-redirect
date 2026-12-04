<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;

/**
 * The answer for a request path: a redirect to a location, or 410.
 *
 * An immutable value, made with `new` and every field given — it is never a shared service, and
 * there is nothing for the object manager to inject. The constructor refuses a combination that
 * can't be sent: a redirect without a location, a 410 with one, a status code that isn't one of
 * 301, 302, 303, 307, 308 or 410, or an unknown stage. Whoever builds one (the matcher, the automatic
 * product redirect) finds out at once rather than when the response goes out.
 */
class MatchResult implements MatchResultInterface
{
    /**
     * The status codes that send a location.
     *
     * 303 is here for one answer only: a manual rule whose row an admin edited by hand to hold it
     * (the matcher sends such a rule's visitors to the store's home page). Nothing offers or saves 303.
     */
    public const REDIRECT_CODES = [301, 302, 303, 307, 308];

    /**
     * The status code of a rule written by hand into the database; see REDIRECT_CODES.
     */
    public const SEE_OTHER = 303;

    /**
     * The status code that sends no location: the not-found page, as "gone".
     */
    public const GONE = 410;

    /**
     * @param int|null $redirectId The rule; null for an answer no stored rule gave
     * @param string $stage RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND
     * @param int $statusCode 301, 302, 303, 307, 308 or 410
     * @param string|null $location Absolute and guarded for a redirect; null for 410
     * @param bool $automatic Whether an automatic redirect answered
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private readonly ?int $redirectId,
        private readonly string $stage,
        private readonly int $statusCode,
        private readonly ?string $location,
        private readonly bool $automatic
    ) {
        $stages = [RedirectMatcherInterface::STAGE_ALWAYS, RedirectMatcherInterface::STAGE_NOT_FOUND];
        if (!\in_array($stage, $stages, true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown redirect stage "%s".', $stage));
        }
        $sendable = $statusCode === self::GONE
            ? $location === null
            : \in_array($statusCode, self::REDIRECT_CODES, true) && $location !== null && $location !== '';
        if (!$sendable) {
            throw new \InvalidArgumentException(\sprintf(
                'A %d answer with %s can\'t be sent.',
                $statusCode,
                $location === null ? 'no location' : 'the location "' . $location . '"'
            ));
        }
    }

    /**
     * @inheritDoc
     */
    public function getRedirectId(): ?int
    {
        return $this->redirectId;
    }

    /**
     * @inheritDoc
     */
    public function getStage(): string
    {
        return $this->stage;
    }

    /**
     * @inheritDoc
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @inheritDoc
     */
    public function getLocation(): ?string
    {
        return $this->location;
    }

    /**
     * @inheritDoc
     */
    public function isAutomatic(): bool
    {
        return $this->automatic;
    }
}

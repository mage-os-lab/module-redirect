<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Redirect;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Target\UrlParts;

/**
 * The one validation of a redirect rule, whichever way it arrives: the repository (so REST and the
 * admin), the importer and the CLI all call it, and none adds rules of its own.
 *
 * Every message names the field it is about by its REST name, so an API client, an import row and
 * an admin form can all point at it. The name is written into the message, never passed as a
 * parameter: REST returns a message unrendered, its parameters apart, so a client would read
 * `"%1" is …`. All problems are reported at once, not the first only.
 *
 * The request path is checked in its stored form (PathNormaliser), since that is what is matched
 * and what the limits are about. Uniqueness needs the database and is the resource model's
 * (ResourceModel\Redirect::findRedirectIdsByPath()); whether an entity target exists is decided
 * when the rule fires (an inactive or missing one skips the rule and is logged).
 *
 * The target checks are defence in depth: Target\SafeLocation still guards every Location header
 * when a rule fires, but a rule that could only ever be refused there is refused here instead,
 * where the person writing it sees why.
 */
class Validator
{
    /**
     * The request path column's length, in characters.
     */
    public const MAX_PATH_LENGTH = 255;

    /**
     * The target path column's length, in characters.
     */
    public const MAX_TARGET_LENGTH = 1024;

    /**
     * Each `*` is a capture and a lazy match; more make a pattern slow to match and hard to read.
     */
    public const MAX_WILDCARDS = 5;

    /**
     * The one format `expires_at` is accepted in, always UTC.
     */
    public const EXPIRES_AT_FORMAT = 'Y-m-d H:i:s';

    private const TARGET_TYPES = [
        RedirectInterface::TARGET_TYPE_URL,
        RedirectInterface::TARGET_TYPE_PRODUCT,
        RedirectInterface::TARGET_TYPE_CATEGORY,
        RedirectInterface::TARGET_TYPE_CMS_PAGE,
    ];

    private const SOURCES = [RedirectInterface::SOURCE_MANUAL, RedirectInterface::SOURCE_AUTO];

    private const SAFE_SCHEMES = ['http', 'https'];

    /**
     * The comment column's size, in bytes (MySQL `text`).
     */
    public const MAX_COMMENT_BYTES = 65535;

    /**
     * The largest priority: the `sort_order` column is an unsigned 32-bit integer.
     */
    public const MAX_SORT_ORDER = 4294967295;

    /**
     * @param PathNormaliser $pathNormaliser
     * @param DateTime $dateTime
     * @param StoreManagerInterface $storeManager
     * @param UrlParts $urlParts The scheme and host check Target\SafeLocation makes too
     * @param StoreRootCategory $storeRootCategory Says whether category 0 can apply in a store view
     */
    public function __construct(
        private readonly PathNormaliser $pathNormaliser,
        private readonly DateTime $dateTime,
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlParts $urlParts,
        private readonly StoreRootCategory $storeRootCategory
    ) {
    }

    /**
     * Refuse a rule that breaks any limit, naming every field at fault.
     *
     * With one problem the exception's message is that problem; with more, the message is
     * Magento's "One or more input exceptions have occurred." and getErrors() lists each, which
     * REST returns as the response's `errors`.
     *
     * @param RedirectInterface $redirect
     * @param RedirectInterface|null $stored The rule as stored before this change, when there is one
     *                                       and the caller has it: see getErrors()
     * @throws InputException
     * @return void
     */
    public function validate(RedirectInterface $redirect, ?RedirectInterface $stored = null): void
    {
        $errors = $this->getErrors($redirect, $stored);
        if ($errors === []) {
            return;
        }

        $exception = new InputException();
        foreach ($errors as $error) {
            $exception->addError($error);
        }

        throw $exception;
    }

    /**
     * Every problem with a rule, without throwing; empty when the rule may be saved.
     *
     * For a caller that collects problems across many rules before writing any, as the importer
     * does for a whole file.
     *
     * `$stored` is the rule as it was stored before the change. When the change does nothing but
     * switch an active rule off, the expiry check is skipped: disabling a rule isn't renewing it, so
     * an expired rule can still be switched off (PLAN-I §6.11). Every other check still runs. Without
     * `$stored` (a new rule, an import, an existing caller) every past date is refused.
     *
     * @param RedirectInterface $redirect
     * @param RedirectInterface|null $stored
     * @return Phrase[]
     */
    public function getErrors(RedirectInterface $redirect, ?RedirectInterface $stored = null): array
    {
        $path = $this->pathNormaliser->normalise($redirect->getRequestPath());

        return array_merge(
            $this->pathErrors($path, $redirect->getNotFoundOnly()),
            $this->targetErrors($redirect, $path),
            $this->redirectTypeErrors($redirect->getRedirectType()),
            $this->sourceErrors($redirect->getSource(), $redirect->getNotFoundOnly()),
            $this->sortOrderErrors($redirect),
            $this->storeErrors($redirect->getStoreIds()),
            $this->commentErrors($redirect->getComment()),
            $this->onlySwitchesOff($redirect, $stored) ? [] : $this->expiryErrors($redirect->getExpiresAt())
        );
    }

    /**
     * Whether a change does nothing but switch a stored, active rule off.
     *
     * Every field the validator or a visitor can see is compared: the request path in its stored form,
     * the target, the status, the stage, the source, the store views, the comment and the expiry.
     *
     * @param RedirectInterface $redirect
     * @param RedirectInterface|null $stored
     * @return bool
     */
    private function onlySwitchesOff(RedirectInterface $redirect, ?RedirectInterface $stored): bool
    {
        if ($stored === null || !$stored->getIsActive() || $redirect->getIsActive()) {
            return false;
        }
        $storeIds    = array_map('intval', $redirect->getStoreIds());
        $storedStore = array_map('intval', $stored->getStoreIds());
        sort($storeIds);
        sort($storedStore);

        return $storeIds === $storedStore
            && $this->pathNormaliser->normalise($redirect->getRequestPath())
                === $this->pathNormaliser->normalise($stored->getRequestPath())
            && $redirect->getTargetType() === $stored->getTargetType()
            && $redirect->getTargetPath() === $stored->getTargetPath()
            && $redirect->getTargetEntityId() === $stored->getTargetEntityId()
            && $redirect->getRedirectType() === $stored->getRedirectType()
            && $redirect->getNotFoundOnly() === $stored->getNotFoundOnly()
            && $redirect->getSource() === $stored->getSource()
            && $redirect->getSortOrder() === $stored->getSortOrder()
            && $redirect->getComment() === $stored->getComment()
            && $redirect->getExpiresAt() === $stored->getExpiresAt();
    }

    /**
     * A comment must fit its column and be text.
     *
     * @param string|null $comment
     * @return Phrase[]
     */
    private function commentErrors(?string $comment): array
    {
        if ($comment === null) {
            return [];
        }
        if (!mb_check_encoding($comment, 'UTF-8')) {
            return [__('"comment" is not valid UTF-8 text.')];
        }
        if (\strlen($comment) > self::MAX_COMMENT_BYTES) {
            return [__(
                '"comment" is %1 bytes long; the most allowed is %2.',
                \strlen($comment),
                self::MAX_COMMENT_BYTES
            )];
        }

        return [];
    }

    /**
     * The request path's limits, on its stored form.
     *
     * @param string $path Normalised
     * @param bool $notFoundOnly
     * @return Phrase[]
     */
    private function pathErrors(string $path, bool $notFoundOnly): array
    {
        if ($path === '') {
            return [__(
                '"request_path" is required: the path to redirect, relative to the store\'s base URL,'
                . ' such as old-page.html.'
            )];
        }
        if (!mb_check_encoding($path, 'UTF-8')) {
            return [__('"request_path" is not valid UTF-8 text.')];
        }

        $errors = [];
        if ($this->hasControlCharacter($path)) {
            $errors[] = __('"request_path" contains a control character, such as a line break or a tab.');
        }
        $length = mb_strlen($path, 'UTF-8');
        if ($length > self::MAX_PATH_LENGTH) {
            $errors[] = __(
                '"request_path" is %1 characters long; the most allowed is %2.',
                $length,
                self::MAX_PATH_LENGTH
            );
        }
        $wildcards = substr_count($path, '*');
        if ($wildcards > self::MAX_WILDCARDS) {
            $errors[] = __(
                '"request_path" has %1 "*" wildcards; the most a rule may have is %2.',
                $wildcards,
                self::MAX_WILDCARDS
            );
        }
        if ($path === '*' && !$notFoundOnly) {
            // It would take over every page of the store, live ones included.
            $errors[] = __(
                '"request_path" "*" on its own matches every URL, so it is allowed only on a rule that'
                . ' applies when a page is not found ("not_found_only").'
            );
        }

        return $errors;
    }

    /**
     * The target's limits: its type, that it is there, and that it is safe to send a visitor to.
     *
     * A 410 rule answers "gone" and sends no one anywhere, so it needs no target.
     *
     * @param RedirectInterface $redirect
     * @param string $path The normalised request path
     * @return Phrase[]
     */
    private function targetErrors(RedirectInterface $redirect, string $path): array
    {
        $targetType = $redirect->getTargetType();
        if (!\in_array($targetType, self::TARGET_TYPES, true)) {
            return [__(
                '"target_type" "%1" is not one of: %2.',
                $targetType,
                implode(', ', self::TARGET_TYPES)
            )];
        }

        $gone = $redirect->getRedirectType() === 410;
        if ($targetType !== RedirectInterface::TARGET_TYPE_URL) {
            if ($gone) {
                return [];
            }
            $entityId = $redirect->getTargetEntityId();
            if ($targetType === RedirectInterface::TARGET_TYPE_CATEGORY && $entityId === 0) {
                return $this->rootCategoryErrors($redirect->getStoreIds());
            }
            if ((int) $entityId < 1) {
                return [__('"target_entity_id" is required when "target_type" is %1.', $targetType)];
            }

            return [];
        }

        $target = (string) $redirect->getTargetPath();
        if (trim($target) === '') {
            return $gone ? [] : [__(
                '"target_path" is required when "target_type" is url: the path or URL to redirect to.'
            )];
        }
        if (!mb_check_encoding($target, 'UTF-8')) {
            return [__('"target_path" is not valid UTF-8 text.')];
        }

        $errors = [];
        if (preg_match('/^\s|\s$/u', $target) === 1) {
            // Not trimmed here: the rule would be saved as something its author didn't write.
            $errors[] = __('"target_path" has a space or other white space at its start or end; remove it.');
        }
        if ($this->hasControlCharacter($target)) {
            $errors[] = __('"target_path" contains a control character, such as a line break or a tab.');
        }
        $length = mb_strlen($target, 'UTF-8');
        if ($length > self::MAX_TARGET_LENGTH) {
            $errors[] = __(
                '"target_path" is %1 characters long; the most allowed is %2.',
                $length,
                self::MAX_TARGET_LENGTH
            );
        }
        $errors = array_merge(
            $errors,
            $this->captureErrors($target, substr_count($path, '*')),
            $this->absoluteTargetErrors($target)
        );
        if (!$gone && $path !== '' && $this->leadsBack($target, $path)) {
            $errors[] = __('"target_path" leads back to "request_path", so the rule would redirect to itself.');
        }

        return $errors;
    }

    /**
     * Category 0, the installation root, is allowed only where it can apply.
     *
     * It applies in store views whose store (store group) has no root category of its own, so a rule
     * for all store views (store 0) may hold it: it then applies where it can, and nowhere else. A rule
     * limited to store views is refused when none of them is in such a store, since it could never
     * apply. Store IDs that don't exist are the store check's to report.
     *
     * @param int[] $storeIds
     * @return Phrase[]
     */
    private function rootCategoryErrors(array $storeIds): array
    {
        if (\in_array(0, $storeIds, true)) {
            return [];
        }
        $known = array_map('intval', array_keys($this->storeManager->getStores(true)));
        $named = array_values(array_intersect($storeIds, $known));
        foreach ($named as $storeId) {
            if ($this->storeRootCategory->hasNoRootOfItsOwn($storeId)) {
                return [];
            }
        }
        if ($named === []) {
            return [];
        }

        return [__(
            '"target_entity_id" is 0, the installation root category, which applies only in stores whose root'
            . ' category is 0; every store this rule is limited to has a root category of its own. Choose a'
            . ' category, or apply the rule to all stores.'
        )];
    }

    /**
     * The priority must be a whole number from 0 up, as the column holds it.
     *
     * The getter reads an int, which would turn "abc" or "1.5" held by a loosely typed caller into 0 or
     * 1 without a word, so a rule that is a model is asked for what it holds. Unset is the default, 0.
     *
     * @param RedirectInterface $redirect
     * @return Phrase[]
     */
    private function sortOrderErrors(RedirectInterface $redirect): array
    {
        $held = $redirect instanceof DataObject
            ? $redirect->getData(RedirectInterface::SORT_ORDER)
            : $redirect->getSortOrder();
        if ($held === null || $held === '') {
            return [];
        }
        $whole = \is_int($held) || (\is_string($held) && preg_match('/^-?\d+\z/', $held) === 1);
        if ($whole && (int) $held >= 0 && (int) $held <= self::MAX_SORT_ORDER) {
            return [];
        }

        return [__(
            '"Priority" %1 is not allowed: use a whole number, 0 or more. The lower number wins when two'
            . ' rules are equally specific.',
            \is_scalar($held) ? (string) $held : '(not a number)'
        )];
    }

    /**
     * Whether valid UTF-8 text holds a control character (C0, DEL or C1).
     *
     * A control character in a Location header can split it into headers of the attacker's
     * choosing; one in a stored path can never be requested.
     *
     * @param string $value
     * @return bool
     */
    private function hasControlCharacter(string $value): bool
    {
        return preg_match('/\p{Cc}/u', $value) === 1;
    }

    /**
     * Every `$n` in the target must name one of the request path's `*` captures, counted from 1.
     *
     * @param string $target
     * @param int $wildcards The number of `*` in the request path
     * @return Phrase[]
     */
    private function captureErrors(string $target, int $wildcards): array
    {
        preg_match_all('/\$(\d+)/', $target, $matches);
        $captures = array_unique(array_map('intval', $matches[1]));
        sort($captures);

        $errors = [];
        foreach ($captures as $capture) {
            if ($capture === 0) {
                $errors[] = __('"target_path" uses $0; captures are numbered from $1.');
            } elseif ($capture > $wildcards) {
                $errors[] = __(
                    '"target_path" uses $%1, but "request_path" has only %2 "*" to capture from.',
                    $capture,
                    $wildcards
                );
            }
        }

        return $errors;
    }

    /**
     * A target with a scheme must be an http or https URL whose scheme and host are written out.
     *
     * The scheme is the text before the first colon of the target's first segment, so a capture
     * there (`$1:…`, `http$1://…`) is caught whether or not the rest reads as a URL: filled in,
     * it could turn the target into `javascript:` or move it to another host.
     *
     * @param string $target
     * @return Phrase[]
     */
    private function absoluteTargetErrors(string $target): array
    {
        $firstSegment = substr($target, 0, strcspn($target, '/?#'));
        $colon        = strpos($firstSegment, ':');
        if ($colon !== false && preg_match('/\$\d/', substr($firstSegment, 0, $colon)) === 1) {
            return [__(
                '"target_path" has a capture ($1 to $%1) in its scheme; captures may be used in the path'
                . ' and query only, so where the rule sends visitors stays fixed.',
                self::MAX_WILDCARDS
            )];
        }

        $scheme = $this->urlParts->scheme($target);
        if ($scheme === null) {
            return [];
        }
        if (!\in_array(strtolower($scheme), self::SAFE_SCHEMES, true)) {
            return [__(
                '"target_path" uses the "%1:" scheme; a target is a path, or an http or https URL.',
                $scheme
            )];
        }
        $authority = $this->urlParts->rawAuthority($target);
        if ($authority === null || $authority === '') {
            return [__('"target_path" "%1" is not a complete URL: it has no host.', $target)];
        }
        if (!$this->urlParts->isPlainHost($authority)) {
            // The same check Target\SafeLocation makes when the rule fires, which would refuse it then.
            return [__(
                '"target_path" "%1" has a user name, a password or a backslash in its host part, which is not'
                . ' allowed in a redirect target.',
                $target
            )];
        }
        if (preg_match('/\$\d/', $authority) === 1) {
            return [__(
                '"target_path" has a capture ($1 to $%1) in its host; captures may be used in the path and'
                . ' query only, so where the rule sends visitors stays fixed.',
                self::MAX_WILDCARDS
            )];
        }

        return [];
    }

    /**
     * Whether a relative target sends the visitor back to the path they asked for.
     *
     * True when the target, stored the way a request path is, is the request path; for a pattern,
     * when it puts every capture back in its own place (`old/*` to `old/$1`). An absolute target
     * names a host this class can't compare with the store's, so it is never called a loop here.
     *
     * @param string $target
     * @param string $path The normalised request path
     * @return bool
     */
    private function leadsBack(string $target, string $path): bool
    {
        if ($this->urlParts->scheme($target) !== null) {
            return false;
        }

        $normalisedTarget = $this->pathNormaliser->normalise($target);
        if ($normalisedTarget === $path) {
            return true;
        }

        preg_match_all('/\$(\d+)/', $normalisedTarget, $matches);
        if ($matches[1] === []) {
            return false;
        }
        $captures = array_map('intval', $matches[1]);

        return $captures === range(1, \count($captures))
            && preg_replace('/\$\d+/', '*', $normalisedTarget) === $path;
    }

    /**
     * The status code must be one the module can answer with.
     *
     * @param int $redirectType
     * @return Phrase[]
     */
    private function redirectTypeErrors(int $redirectType): array
    {
        if (\in_array($redirectType, RedirectInterface::REDIRECT_TYPES, true)) {
            return [];
        }

        return [__(
            '"redirect_type" %1 is not one of: %2.',
            $redirectType,
            implode(', ', RedirectInterface::REDIRECT_TYPES)
        )];
    }

    /**
     * The source must be one the module knows, and an automatic rule must be a not-found-only one.
     *
     * The source is part of what makes a rule unique. Automatic rules are 404-only by construction
     * (PLAN-I §2): the module makes them for URLs Magento no longer serves, so one that applied
     * ahead of Magento's own rewrites could take over a page that exists, such as a new product
     * that reused the URL key.
     *
     * @param string $source
     * @param bool $notFoundOnly
     * @return Phrase[]
     */
    private function sourceErrors(string $source, bool $notFoundOnly): array
    {
        if (!\in_array($source, self::SOURCES, true)) {
            return [__('"source" "%1" is not one of: %2.', $source, implode(', ', self::SOURCES))];
        }
        if ($source === RedirectInterface::SOURCE_AUTO && !$notFoundOnly) {
            return [__(
                '"not_found_only" must be set on an automatic rule ("source" "auto"): automatic rules apply only'
                . ' where Magento would answer "page not found", never over a page that exists.'
            )];
        }

        return [];
    }

    /**
     * A rule must name the store views it applies to, and each must exist.
     *
     * Required rather than defaulted, so a client that forgot the field gets an error instead of a
     * rule live in every store view.
     *
     * @param int[] $storeIds
     * @return Phrase[]
     */
    private function storeErrors(array $storeIds): array
    {
        if ($storeIds === []) {
            return [__(
                '"store_ids" is required: list the store IDs the rule applies to, or use [0] for all'
                . ' stores.'
            )];
        }

        $known   = array_map('intval', array_keys($this->storeManager->getStores(true)));
        $unknown = array_values(array_unique(array_diff($storeIds, $known)));
        if ($unknown === []) {
            return [];
        }

        return [__('"store_ids" holds %1, which is not a store ID.', implode(', ', $unknown))];
    }

    /**
     * An expiry, when set, must be a UTC time in the one accepted format, and in the future.
     *
     * A past time would have the expiry job deactivate the rule within the hour of saving it.
     *
     * @param string|null $expiresAt
     * @return Phrase[]
     */
    private function expiryErrors(?string $expiresAt): array
    {
        if ($expiresAt === null) {
            return [];
        }

        $parsed = \DateTimeImmutable::createFromFormat(
            '!' . self::EXPIRES_AT_FORMAT,
            $expiresAt,
            new \DateTimeZone('UTC')
        );
        // The round trip refuses what createFromFormat() quietly rolls over, such as 2027-02-30.
        if ($parsed === false || $parsed->format(self::EXPIRES_AT_FORMAT) !== $expiresAt) {
            return [__('"expires_at" is not a UTC date and time in the format YYYY-MM-DD HH:MM:SS.')];
        }
        if ($parsed->getTimestamp() <= $this->dateTime->gmtTimestamp()) {
            return [__(
                '"expires_at" is not in the future. Set a later time, or leave it empty for a rule'
                . ' that never expires.'
            )];
        }

        return [];
    }
}

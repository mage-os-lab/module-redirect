<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api\Data;

use Magento\Framework\Api\ExtensibleDataInterface;

/**
 * A redirect rule: a request path (exact, or a pattern with `*`) and where it sends the visitor.
 *
 * A rule applies to the store views in getStoreIds() (0 = all store views). An always-apply rule
 * is checked before Magento's own URL rewrites; a not-found-only rule only when Magento would
 * answer 404. The target is a URL or path (which may hold `$1…$n` for a pattern's captures), or a
 * product, category or CMS page, resolved per store view when the rule fires.
 *
 * hits, last_hit_at, created_at and updated_at are read-only: saving ignores them. They have
 * setters only so that a rule fetched over REST can be sent back unchanged — REST refuses a field
 * without a setter.
 *
 * Extensible: other modules add fields through extension_attributes.xml.
 *
 * @api
 */
interface RedirectInterface extends ExtensibleDataInterface
{
    public const REDIRECT_ID      = 'redirect_id';
    public const REQUEST_PATH     = 'request_path';
    public const TARGET_TYPE      = 'target_type';
    public const TARGET_PATH      = 'target_path';
    public const TARGET_ENTITY_ID = 'target_entity_id';
    public const REDIRECT_TYPE    = 'redirect_type';
    public const NOT_FOUND_ONLY   = 'not_found_only';
    public const IS_ACTIVE        = 'is_active';
    public const EXPIRES_AT       = 'expires_at';
    public const SOURCE           = 'source';
    public const SORT_ORDER       = 'sort_order';
    public const COMMENT          = 'comment';
    public const STORE_IDS        = 'store_ids';
    public const HITS             = 'hits';
    public const LAST_HIT_AT      = 'last_hit_at';
    public const CREATED_AT       = 'created_at';
    public const UPDATED_AT       = 'updated_at';

    public const TARGET_TYPE_URL      = 'url';
    public const TARGET_TYPE_PRODUCT  = 'product';
    public const TARGET_TYPE_CATEGORY = 'category';
    public const TARGET_TYPE_CMS_PAGE = 'cms_page';

    /**
     * Added in the admin, over REST or by import.
     */
    public const SOURCE_MANUAL = 'manual';

    /**
     * Created by the module when a product's URLs were removed.
     */
    public const SOURCE_AUTO = 'auto';

    /**
     * The status codes a rule may answer with. 410 serves the not-found page with status 410.
     */
    public const REDIRECT_TYPES = [301, 302, 307, 308, 410];

    /**
     * The priority a manual rule has unless one is given.
     */
    public const DEFAULT_SORT_ORDER = 0;

    /**
     * The priority an automatic rule is created with, so a manual rule of the same specificity wins.
     */
    public const DEFAULT_AUTOMATIC_SORT_ORDER = 10;

    /**
     * Get the rule ID; null until saved.
     *
     * @return int|null
     */
    public function getRedirectId(): ?int;

    /**
     * Set the rule ID.
     *
     * @param int|null $redirectId
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setRedirectId(?int $redirectId): RedirectInterface;

    /**
     * Get the request path, relative to the store view's base URL.
     *
     * It may hold up to five `*` and at most one `?query`.
     *
     * @return string
     */
    public function getRequestPath(): string;

    /**
     * Set the request path.
     *
     * @param string $requestPath
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setRequestPath(string $requestPath): RedirectInterface;

    /**
     * Get the target type: one of the TARGET_TYPE_* constants.
     *
     * @return string
     */
    public function getTargetType(): string;

    /**
     * Set the target type.
     *
     * @param string $targetType
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setTargetType(string $targetType): RedirectInterface;

    /**
     * Get the target path or URL, for target type `url`; may hold `$1…$n`.
     *
     * @return string|null
     */
    public function getTargetPath(): ?string;

    /**
     * Set the target path or URL.
     *
     * @param string|null $targetPath
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setTargetPath(?string $targetPath): RedirectInterface;

    /**
     * Get the product, category or CMS page ID, for the entity target types.
     *
     * @return int|null
     */
    public function getTargetEntityId(): ?int;

    /**
     * Set the target entity ID.
     *
     * @param int|null $targetEntityId
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setTargetEntityId(?int $targetEntityId): RedirectInterface;

    /**
     * Get the status code: one of REDIRECT_TYPES.
     *
     * @return int
     */
    public function getRedirectType(): int;

    /**
     * Set the status code.
     *
     * @param int $redirectType
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setRedirectType(int $redirectType): RedirectInterface;

    /**
     * Whether the rule applies only when Magento would answer 404.
     *
     * @return bool
     */
    public function getNotFoundOnly(): bool;

    /**
     * Set whether the rule applies only when Magento would answer 404.
     *
     * @param bool $notFoundOnly
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setNotFoundOnly(bool $notFoundOnly): RedirectInterface;

    /**
     * Whether the rule is active.
     *
     * @return bool
     */
    public function getIsActive(): bool;

    /**
     * Set whether the rule is active.
     *
     * @param bool $isActive
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setIsActive(bool $isActive): RedirectInterface;

    /**
     * Get when the rule is deactivated, as UTC `Y-m-d H:i:s`; null = never.
     *
     * @return string|null
     */
    public function getExpiresAt(): ?string;

    /**
     * Set when the rule is deactivated (UTC `Y-m-d H:i:s`, in the future), or null for never.
     *
     * @param string|null $expiresAt
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setExpiresAt(?string $expiresAt): RedirectInterface;

    /**
     * Get where the rule came from: SOURCE_MANUAL or SOURCE_AUTO.
     *
     * @return string
     */
    public function getSource(): string;

    /**
     * Set where the rule came from.
     *
     * @param string $source
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setSource(string $source): RedirectInterface;

    /**
     * Get the priority: when two rules are equally specific, the lower number wins.
     *
     * Specificity decides first (see docs/matching.md); the priority only separates rules that tie.
     * Manual rules default to 0, automatic ones are created with 10.
     *
     * @return int
     */
    public function getSortOrder(): int;

    /**
     * Set the priority: a whole number, 0 or more; the lower number wins a tie in specificity.
     *
     * @param int $sortOrder
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setSortOrder(int $sortOrder): RedirectInterface;

    /**
     * Get the merchant's note on the rule.
     *
     * @return string|null
     */
    public function getComment(): ?string;

    /**
     * Set the merchant's note on the rule.
     *
     * @param string|null $comment
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setComment(?string $comment): RedirectInterface;

    /**
     * Get the store view IDs the rule applies to; [0] = all store views.
     *
     * @return int[]
     */
    public function getStoreIds(): array;

    /**
     * Set the store view IDs the rule applies to; required, [0] for all store views.
     *
     * @param int[] $storeIds
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setStoreIds(array $storeIds): RedirectInterface;

    /**
     * Get how often the rule has been served, across store views. Read-only.
     *
     * @return int
     */
    public function getHits(): int;

    /**
     * Ignored on save; present so a fetched rule can be sent back unchanged.
     *
     * @param int $hits
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setHits(int $hits): RedirectInterface;

    /**
     * Get when the rule was last served, as UTC `Y-m-d H:i:s`; null = never. Read-only.
     *
     * @return string|null
     */
    public function getLastHitAt(): ?string;

    /**
     * Ignored on save; present so a fetched rule can be sent back unchanged.
     *
     * @param string|null $lastHitAt
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setLastHitAt(?string $lastHitAt): RedirectInterface;

    /**
     * Get when the rule was created. Read-only.
     *
     * @return string|null
     */
    public function getCreatedAt(): ?string;

    /**
     * Ignored on save; present so a fetched rule can be sent back unchanged.
     *
     * @param string|null $createdAt
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setCreatedAt(?string $createdAt): RedirectInterface;

    /**
     * Get when the rule was last changed. Read-only.
     *
     * @return string|null
     */
    public function getUpdatedAt(): ?string;

    /**
     * Ignored on save; present so a fetched rule can be sent back unchanged.
     *
     * @param string|null $updatedAt
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setUpdatedAt(?string $updatedAt): RedirectInterface;

    /**
     * Get the extension attributes.
     *
     * @return \MageOS\Redirect\Api\Data\RedirectExtensionInterface|null
     */
    public function getExtensionAttributes(): ?RedirectExtensionInterface;

    /**
     * Set the extension attributes.
     *
     * @param \MageOS\Redirect\Api\Data\RedirectExtensionInterface $extensionAttributes
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function setExtensionAttributes(RedirectExtensionInterface $extensionAttributes): RedirectInterface;
}

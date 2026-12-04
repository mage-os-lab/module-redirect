<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\Model\AbstractExtensibleModel;
use MageOS\Redirect\Api\Data\RedirectExtensionInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;

/**
 * A redirect rule.
 *
 * Typed accessors over the row. A field that was never set reads as the column's default (an
 * active, always-apply 301 to a URL, added by hand), so a rule built from only the fields a caller
 * cares about — a REST body with a path, a target and store views — is the common case, not a
 * special one.
 *
 * The resource model owns everything a save derives: the stored form of the path, the store links,
 * the timestamps, and the read-only hit totals (ResourceModel\Redirect).
 */
class Redirect extends AbstractExtensibleModel implements RedirectInterface
{
    /**
     * Saves and deletes dispatch `mageos_redirect_save_commit_after` / `_delete_commit_after`, which
     * turn every rule change, however it was made, into one `mageos_redirect_rules_changed`
     * (etc/events.xml, PLAN-I §6.13).
     *
     * @var string
     */
    protected $_eventPrefix = 'mageos_redirect';

    /**
     * The key the rule is passed under in those events: `$observer->getEvent()->getData('redirect')`.
     *
     * @var string
     */
    protected $_eventObject = 'redirect';

    /**
     * Initialise the resource model.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(RedirectResource::class);
    }

    /**
     * @inheritdoc
     */
    public function getRedirectId(): ?int
    {
        $redirectId = $this->getData(self::REDIRECT_ID);

        return $redirectId === null || $redirectId === '' ? null : (int) $redirectId;
    }

    /**
     * @inheritdoc
     */
    public function setRedirectId(?int $redirectId): RedirectInterface
    {
        return $this->setData(self::REDIRECT_ID, $redirectId);
    }

    /**
     * @inheritdoc
     */
    public function getRequestPath(): string
    {
        return (string) $this->getData(self::REQUEST_PATH);
    }

    /**
     * @inheritdoc
     */
    public function setRequestPath(string $requestPath): RedirectInterface
    {
        return $this->setData(self::REQUEST_PATH, $requestPath);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as `url`, the column's default.
     */
    public function getTargetType(): string
    {
        $targetType = $this->getData(self::TARGET_TYPE);

        return $targetType === null ? self::TARGET_TYPE_URL : (string) $targetType;
    }

    /**
     * @inheritdoc
     */
    public function setTargetType(string $targetType): RedirectInterface
    {
        return $this->setData(self::TARGET_TYPE, $targetType);
    }

    /**
     * @inheritdoc
     */
    public function getTargetPath(): ?string
    {
        $targetPath = $this->getData(self::TARGET_PATH);

        return $targetPath === null ? null : (string) $targetPath;
    }

    /**
     * @inheritdoc
     */
    public function setTargetPath(?string $targetPath): RedirectInterface
    {
        return $this->setData(self::TARGET_PATH, $targetPath);
    }

    /**
     * @inheritdoc
     */
    public function getTargetEntityId(): ?int
    {
        $entityId = $this->getData(self::TARGET_ENTITY_ID);

        return $entityId === null || $entityId === '' ? null : (int) $entityId;
    }

    /**
     * @inheritdoc
     */
    public function setTargetEntityId(?int $targetEntityId): RedirectInterface
    {
        return $this->setData(self::TARGET_ENTITY_ID, $targetEntityId);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as 301, the column's default.
     */
    public function getRedirectType(): int
    {
        $redirectType = $this->getData(self::REDIRECT_TYPE);

        return $redirectType === null ? 301 : (int) $redirectType;
    }

    /**
     * @inheritdoc
     */
    public function setRedirectType(int $redirectType): RedirectInterface
    {
        return $this->setData(self::REDIRECT_TYPE, $redirectType);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as false (always apply), the column's default.
     */
    public function getNotFoundOnly(): bool
    {
        return (bool) $this->getData(self::NOT_FOUND_ONLY);
    }

    /**
     * @inheritdoc
     *
     * Stored as 1 or 0, as the column holds it.
     */
    public function setNotFoundOnly(bool $notFoundOnly): RedirectInterface
    {
        return $this->setData(self::NOT_FOUND_ONLY, $notFoundOnly ? 1 : 0);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as true, the column's default.
     */
    public function getIsActive(): bool
    {
        $isActive = $this->getData(self::IS_ACTIVE);

        return $isActive === null ? true : (bool) $isActive;
    }

    /**
     * @inheritdoc
     *
     * Stored as 1 or 0, as the column holds it.
     */
    public function setIsActive(bool $isActive): RedirectInterface
    {
        return $this->setData(self::IS_ACTIVE, $isActive ? 1 : 0);
    }

    /**
     * @inheritdoc
     *
     * An empty string — what a cleared form field posts — reads as null (never expires).
     */
    public function getExpiresAt(): ?string
    {
        $expiresAt = $this->getData(self::EXPIRES_AT);

        return $expiresAt === null || $expiresAt === '' ? null : (string) $expiresAt;
    }

    /**
     * @inheritdoc
     */
    public function setExpiresAt(?string $expiresAt): RedirectInterface
    {
        return $this->setData(self::EXPIRES_AT, $expiresAt);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as `manual`, the column's default.
     */
    public function getSource(): string
    {
        $source = $this->getData(self::SOURCE);

        return $source === null ? self::SOURCE_MANUAL : (string) $source;
    }

    /**
     * @inheritdoc
     */
    public function setSource(string $source): RedirectInterface
    {
        return $this->setData(self::SOURCE, $source);
    }

    /**
     * @inheritdoc
     *
     * Unset reads as 0, the column's default; an automatic rule's 10 is given by whoever creates it.
     */
    public function getSortOrder(): int
    {
        $sortOrder = $this->getData(self::SORT_ORDER);

        return $sortOrder === null || $sortOrder === '' ? self::DEFAULT_SORT_ORDER : (int) $sortOrder;
    }

    /**
     * @inheritdoc
     */
    public function setSortOrder(int $sortOrder): RedirectInterface
    {
        return $this->setData(self::SORT_ORDER, $sortOrder);
    }

    /**
     * @inheritdoc
     */
    public function getComment(): ?string
    {
        $comment = $this->getData(self::COMMENT);

        return $comment === null ? null : (string) $comment;
    }

    /**
     * @inheritdoc
     */
    public function setComment(?string $comment): RedirectInterface
    {
        return $this->setData(self::COMMENT, $comment);
    }

    /**
     * @inheritdoc
     *
     * Reads an array, or a comma-separated list as a form may post it. Anything that is not a
     * number is left out rather than read as 0, which would mean every store view.
     */
    public function getStoreIds(): array
    {
        $storeIds = $this->getData(self::STORE_IDS);
        if (\is_string($storeIds)) {
            $storeIds = explode(',', $storeIds);
        }
        $numeric = array_filter((array) $storeIds, static fn (mixed $storeId): bool => is_numeric($storeId));

        return array_values(array_map('intval', $numeric));
    }

    /**
     * @inheritdoc
     */
    public function setStoreIds(array $storeIds): RedirectInterface
    {
        return $this->setData(self::STORE_IDS, array_values(array_map('intval', $storeIds)));
    }

    /**
     * @inheritdoc
     */
    public function getHits(): int
    {
        return (int) $this->getData(self::HITS);
    }

    /**
     * @inheritdoc
     */
    public function setHits(int $hits): RedirectInterface
    {
        return $this->setData(self::HITS, $hits);
    }

    /**
     * @inheritdoc
     */
    public function getLastHitAt(): ?string
    {
        $lastHitAt = $this->getData(self::LAST_HIT_AT);

        return $lastHitAt === null || $lastHitAt === '' ? null : (string) $lastHitAt;
    }

    /**
     * @inheritdoc
     */
    public function setLastHitAt(?string $lastHitAt): RedirectInterface
    {
        return $this->setData(self::LAST_HIT_AT, $lastHitAt);
    }

    /**
     * @inheritdoc
     */
    public function getCreatedAt(): ?string
    {
        $createdAt = $this->getData(self::CREATED_AT);

        return $createdAt === null || $createdAt === '' ? null : (string) $createdAt;
    }

    /**
     * @inheritdoc
     */
    public function setCreatedAt(?string $createdAt): RedirectInterface
    {
        return $this->setData(self::CREATED_AT, $createdAt);
    }

    /**
     * @inheritdoc
     */
    public function getUpdatedAt(): ?string
    {
        $updatedAt = $this->getData(self::UPDATED_AT);

        return $updatedAt === null || $updatedAt === '' ? null : (string) $updatedAt;
    }

    /**
     * @inheritdoc
     */
    public function setUpdatedAt(?string $updatedAt): RedirectInterface
    {
        return $this->setData(self::UPDATED_AT, $updatedAt);
    }

    /**
     * @inheritdoc
     *
     * AbstractExtensibleModel creates the object on first read, so a caller never meets null.
     */
    public function getExtensionAttributes(): ?RedirectExtensionInterface
    {
        /** @var RedirectExtensionInterface|null $extensionAttributes */
        $extensionAttributes = $this->_getExtensionAttributes();

        return $extensionAttributes;
    }

    /**
     * @inheritdoc
     */
    public function setExtensionAttributes(RedirectExtensionInterface $extensionAttributes): RedirectInterface
    {
        return $this->_setExtensionAttributes($extensionAttributes);
    }
}

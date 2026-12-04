<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Phrase;

/**
 * One row of an import file, read into a rule's fields.
 *
 * A row for the Delete behaviour carries its identity only (path, store views, source); the other
 * fields hold their defaults and are never looked at. A row that could not be read has `errors`.
 */
class Row
{
    /**
     * @param int $key The row's 0-based position under the header
     * @param string $requestPath As written in the file
     * @param string $normalisedPath As it would be stored
     * @param int[] $storeIds Ascending
     * @param string $source
     * @param string $targetType
     * @param string|null $targetPath
     * @param int|null $targetEntityId
     * @param int $redirectType
     * @param bool $notFoundOnly
     * @param bool $isActive
     * @param string|null $expiresAt
     * @param string|null $comment
     * @param int $sortOrder The priority; the source's default (manual 0, automatic 10) when the cell was empty
     * @param Phrase[] $errors
     */
    public function __construct(
        public readonly int $key,
        public readonly string $requestPath,
        public readonly string $normalisedPath,
        public readonly array $storeIds,
        public readonly string $source,
        public readonly string $targetType = 'url',
        public readonly ?string $targetPath = null,
        public readonly ?int $targetEntityId = null,
        public readonly int $redirectType = 301,
        public readonly bool $notFoundOnly = false,
        public readonly bool $isActive = true,
        public readonly ?string $expiresAt = null,
        public readonly ?string $comment = null,
        public readonly int $sortOrder = 0,
        public readonly array $errors = []
    ) {
    }

    /**
     * Whether the row was read without problems.
     *
     * @return bool
     */
    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /**
     * The row's number as the import report shows it: 1 is the first row under the header.
     *
     * @return int
     */
    public function number(): int
    {
        return $this->key + 1;
    }
}

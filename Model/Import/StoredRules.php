<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;

/**
 * What the importer needs to know about the rules already stored, read through the module's own
 * resource model and collection (no SQL here).
 *
 * `covering()` is the very query that enforces uniqueness on save, so the importer's idea of a
 * conflict is the repository's.
 */
class StoredRules
{
    /**
     * @param RedirectResource $resource
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(
        private readonly RedirectResource $resource,
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * The rules with this stored path and source that apply to any of the store views.
     *
     * @param string $normalisedPath
     * @param string $source
     * @param int[] $storeIds
     * @return int[][] Rule ID => which of the given store views it covers
     * @phpstan-return array<int, list<int>>
     */
    public function covering(string $normalisedPath, string $source, array $storeIds): array
    {
        return $this->resource->findRedirectIdsByPath($normalisedPath, $source, $storeIds);
    }

    /**
     * Every store view each of the rules applies to.
     *
     * @param int[] $redirectIds
     * @return int[][] Rule ID => store view IDs, ascending
     * @phpstan-return array<int, list<int>>
     */
    public function storeIds(array $redirectIds): array
    {
        return $this->resource->lookupStoreIds($redirectIds);
    }

    /**
     * The IDs of every rule that has one of the sources.
     *
     * @param string[] $sources
     * @return int[]
     */
    public function idsBySource(array $sources): array
    {
        if ($sources === []) {
            return [];
        }

        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter(RedirectInterface::SOURCE, ['in' => array_values($sources)]);

        return array_map('intval', $collection->getAllIds());
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Converts between the `store_view_code` cell and store view IDs, for import and export alike.
 *
 * A cell is `all` (store view ID 0, every store view) or store view codes separated by commas. A
 * code that is not a store view is refused, never skipped: a rule quietly left out of a store view
 * would only show up as a missing redirect.
 */
class StoreViewCodes
{
    /**
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * The store view IDs a cell names, ascending and without repeats.
     *
     * @param string $cell
     * @throws LocalizedException The cell is empty or names a code that is not a store view
     * @return int[]
     */
    public function toIds(string $cell): array
    {
        $codes = [];
        foreach (explode(',', $cell) as $code) {
            $code = strtolower(trim($code));
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        if ($codes === []) {
            throw new LocalizedException(__(
                '"%1" is required: use "%2" for every store, or list store codes separated by commas.',
                Columns::STORE_VIEW_CODE,
                Columns::ALL_STORE_VIEWS
            ));
        }

        $idsByCode = [];
        foreach ($this->storeManager->getStores(false, true) as $code => $store) {
            $idsByCode[(string) $code] = (int) $store->getId();
        }

        $ids     = [];
        $unknown = [];
        foreach ($codes as $code) {
            if ($code === Columns::ALL_STORE_VIEWS) {
                $ids[] = 0;
            } elseif (isset($idsByCode[$code])) {
                $ids[] = $idsByCode[$code];
            } else {
                $unknown[] = $code;
            }
        }
        if ($unknown !== []) {
            throw new LocalizedException(__(
                '"%1" has %2, which is not a store code. Use "%3" for every store, or one of: %4.',
                Columns::STORE_VIEW_CODE,
                '"' . implode('", "', array_unique($unknown)) . '"',
                Columns::ALL_STORE_VIEWS,
                implode(', ', array_keys($idsByCode))
            ));
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * The cell for a set of store view IDs: `all` for 0, codes otherwise, in ID order.
     *
     * An ID no store view has is written as the number, which an import then refuses.
     *
     * @param int[] $storeIds
     * @return string
     */
    public function toCell(array $storeIds): string
    {
        return implode(',', $this->names($storeIds));
    }

    /**
     * The same names for a message, separated by a comma and a space.
     *
     * @param int[] $storeIds
     * @return string
     */
    public function describe(array $storeIds): string
    {
        return implode(', ', $this->names($storeIds));
    }

    /**
     * The `all` / code name of each store view ID, in ID order.
     *
     * @param int[] $storeIds
     * @return string[]
     */
    private function names(array $storeIds): array
    {
        $codesById = [];
        foreach ($this->storeManager->getStores(false, true) as $code => $store) {
            $codesById[(int) $store->getId()] = (string) $code;
        }

        $storeIds = array_values(array_unique(array_map('intval', $storeIds)));
        sort($storeIds);

        return array_map(
            static fn (int $id): string => $id === 0 ? Columns::ALL_STORE_VIEWS : ($codesById[$id] ?? (string) $id),
            $storeIds
        );
    }
}

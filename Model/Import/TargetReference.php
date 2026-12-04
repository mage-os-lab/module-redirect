<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Cms\Model\ResourceModel\Page as CmsPageResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Converts between the `target` cell and a rule's target fields, for import and export alike.
 *
 * A cell is a path or URL, or a reference: `product:<sku>`, `category:<id>` or
 * `category:<name path>` (core's product import form: `category:Default Category/Men`), or
 * `cms_page:<identifier>`. A reference is resolved when the file is checked, so a mistyped SKU is
 * refused with its row rather than becoming a rule that can never fire. IDs differ between
 * installations; SKUs and CMS identifiers don't, which is why the file carries those and not IDs.
 *
 * A CMS page identifier is unique only per store view, so one identifier can be a different page in
 * each. A row whose store views reach more than one page is refused as ambiguous.
 *
 * Lookups go through the entities' own resource models (no SQL here).
 */
class TargetReference
{
    private const REFERENCE = '/^(product|category|cms_page):(.*)$/is';

    /**
     * @param ProductResource $productResource
     * @param CategoryResource $categoryResource
     * @param CmsPageResource $cmsPageResource
     * @param StoreManagerInterface $storeManager
     * @param CategoryPaths $categoryPaths Category name paths, for the name form of a category reference
     */
    public function __construct(
        private readonly ProductResource $productResource,
        private readonly CategoryResource $categoryResource,
        private readonly CmsPageResource $cmsPageResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly CategoryPaths $categoryPaths
    ) {
    }

    /**
     * The target fields a cell stands for.
     *
     * @param string $cell
     * @param int[] $storeIds The store views of the row (0 = all), which decide which CMS page is meant
     * @throws LocalizedException A reference that does not resolve, or a CMS identifier that is ambiguous
     * @return mixed[]
     * @phpstan-return array{target_type: string, target_path: string|null, target_entity_id: int|null}
     */
    public function resolve(string $cell, array $storeIds): array
    {
        $cell = trim($cell);
        if (preg_match(self::REFERENCE, $cell, $match) !== 1) {
            return [
                'target_type'      => RedirectInterface::TARGET_TYPE_URL,
                'target_path'      => $cell === '' ? null : $cell,
                'target_entity_id' => null,
            ];
        }

        $type  = strtolower($match[1]);
        $value = trim($match[2]);
        $id    = match ($type) {
            RedirectInterface::TARGET_TYPE_PRODUCT  => $this->productId($value),
            RedirectInterface::TARGET_TYPE_CATEGORY => $this->categoryId($value),
            default                                 => $this->cmsPageId($value, $storeIds),
        };

        return ['target_type' => $type, 'target_path' => null, 'target_entity_id' => $id];
    }

    /**
     * The cell for each rule's target, for a whole page of rules in as few lookups as possible.
     *
     * An entity that no longer exists is written with its ID after a `#` (`product:#12`), which an
     * import refuses by name: the rule is already broken, and the file says so rather than hiding it.
     *
     * A category is written as its name path where it has one that names it alone, otherwise (and
     * always when `$categoryNamePaths` is false) as its ID. Category 0, and a category with no path
     * (the tree root), are IDs in both forms; so is one whose path another category shares, or that
     * reads as an ID, or that starts or ends with a space (the import trims the whole cell, as core does),
     * because an import would not take it back.
     *
     * @param RedirectInterface[] $rules
     * @param bool $categoryNamePaths Whether category targets are written as name paths
     * @return string[] Rule ID => cell
     */
    public function formatAll(array $rules, bool $categoryNamePaths = false): array
    {
        $productIds = [];
        foreach ($rules as $rule) {
            if ($rule->getTargetType() === RedirectInterface::TARGET_TYPE_PRODUCT) {
                $productIds[] = (int) $rule->getTargetEntityId();
            }
        }
        $skus = [];
        if ($productIds !== []) {
            foreach ($this->productResource->getProductsSku(array_values(array_unique($productIds))) as $row) {
                $skus[(int) $row['entity_id']] = (string) $row['sku'];
            }
        }

        $identifiers = [];
        $cells       = [];
        foreach ($rules as $rule) {
            $entityId = (int) $rule->getTargetEntityId();
            $cells[(int) $rule->getRedirectId()] = match ($rule->getTargetType()) {
                RedirectInterface::TARGET_TYPE_PRODUCT  => 'product:' . ($skus[$entityId] ?? '#' . $entityId),
                RedirectInterface::TARGET_TYPE_CATEGORY => 'category:'
                    . ($categoryNamePaths ? $this->categoryName($entityId) : $entityId),
                RedirectInterface::TARGET_TYPE_CMS_PAGE => 'cms_page:'
                    . ($identifiers[$entityId] ??= $this->cmsIdentifier($entityId)),
                default                                 => (string) $rule->getTargetPath(),
            };
        }

        return $cells;
    }

    /**
     * The rules whose category formatAll() writes as an ID in name-path mode because its name path is shared.
     *
     * For the export's notification. A category with no path, one whose path is only digits, and category 0
     * are written as IDs too, as is one whose path starts or ends with a space, but for reasons that need no
     * warning (they are documented), so they are not listed. Only category targets can be in the answer.
     *
     * @param RedirectInterface[] $rules
     * @return array<int, int> Rule ID => category ID
     */
    public function ambiguousCategories(array $rules): array
    {
        $ambiguous = [];
        foreach ($rules as $rule) {
            if ($rule->getTargetType() !== RedirectInterface::TARGET_TYPE_CATEGORY) {
                continue;
            }
            $categoryId = (int) $rule->getTargetEntityId();
            $path       = $this->categoryPaths->pathOf($categoryId);
            if ($path !== null
                && preg_match('/^\d+$/', $path) !== 1
                && trim($path) === $path
                && \count($this->categoryPaths->idsFor($path)) > 1
            ) {
                $ambiguous[(int) $rule->getRedirectId()] = $categoryId;
            }
        }

        return $ambiguous;
    }

    /**
     * The product ID for a SKU.
     *
     * @param string $sku
     * @throws LocalizedException
     * @return int
     */
    private function productId(string $sku): int
    {
        if ($sku === '') {
            throw new LocalizedException(__('"%1" "product:" needs a SKU after the colon.', Columns::TARGET));
        }
        $id = (int) $this->productResource->getIdBySku($sku);
        if ($id < 1) {
            throw new LocalizedException(__('"%1" "product:%2": no product has that SKU.', Columns::TARGET, $sku));
        }

        return $id;
    }

    /**
     * The category ID for a cell value: an ID (digits only), or a name path.
     *
     * An ID of 0 is category 0, the installation root, which has no row to check; the validator decides
     * where a rule may hold it. Any other ID must exist. A name path must name exactly one category:
     * a redirect import never creates categories, as core's product import does.
     *
     * @param string $value
     * @throws LocalizedException
     * @return int
     */
    private function categoryId(string $value): int
    {
        if ($value === '') {
            throw new LocalizedException(__(
                '"%1" "category:" needs a category ID or a name path after the colon, such as category:12 or'
                . ' category:Default Category/Men.',
                Columns::TARGET
            ));
        }
        if (preg_match('/^\d+$/', $value) === 1) {
            $id = (int) $value;
            if ($id > 0 && !$this->categoryResource->checkId($id)) {
                throw new LocalizedException(__(
                    '"%1" "category:%2": no category has that ID.',
                    Columns::TARGET,
                    $value
                ));
            }

            return $id;
        }

        $ids = $this->categoryPaths->idsFor($value);
        if ($ids === []) {
            throw new LocalizedException(__(
                '"%1" "category:%2": no category has that name path. Write it from the store\'s root category,'
                . ' as in category:Default Category/Men, with \\/ for a / inside a name; or use the ID.',
                Columns::TARGET,
                $value
            ));
        }
        if (\count($ids) > 1) {
            throw new LocalizedException(__(
                '"%1" "category:%2" is ambiguous: more than one category has that name path (category IDs %3).'
                . ' Use the ID of the one you mean.',
                Columns::TARGET,
                $value,
                implode(', ', $ids)
            ));
        }

        return $ids[0];
    }

    /**
     * What follows `category:` for a category in the name form of an export.
     *
     * @param int $categoryId
     * @return string
     */
    private function categoryName(int $categoryId): string
    {
        $path = $this->categoryPaths->pathOf($categoryId);
        if ($path === null
            || preg_match('/^\d+$/', $path) === 1
            || trim($path) !== $path
            || $this->categoryPaths->idsFor($path) !== [$categoryId]
        ) {
            return (string) $categoryId;
        }

        return $path;
    }

    /**
     * The one active CMS page the identifier means in every store view the row covers.
     *
     * @param string $identifier
     * @param int[] $storeIds
     * @throws LocalizedException
     * @return int
     */
    private function cmsPageId(string $identifier, array $storeIds): int
    {
        if ($identifier === '') {
            throw new LocalizedException(__(
                '"%1" "cms_page:" needs a page identifier after the colon.',
                Columns::TARGET
            ));
        }

        $pageIds = [];
        foreach ($this->storeViewsFor($storeIds) as $storeId) {
            $pageId = (int) $this->cmsPageResource->checkIdentifier($identifier, $storeId);
            if ($pageId > 0) {
                $pageIds[$pageId] = $pageId;
            }
        }
        if ($pageIds === []) {
            throw new LocalizedException(__(
                '"%1" "cms_page:%2": no active CMS page has that identifier in the row\'s stores.',
                Columns::TARGET,
                $identifier
            ));
        }
        if (\count($pageIds) > 1) {
            throw new LocalizedException(__(
                '"%1" "cms_page:%2" is ambiguous: the row\'s stores use different pages with that'
                . ' identifier (page IDs %3). Give each store its own row.',
                Columns::TARGET,
                $identifier,
                implode(', ', $pageIds)
            ));
        }

        return (int) reset($pageIds);
    }

    /**
     * The store views to look a CMS page up in: those named, or every store view for 0.
     *
     * @param int[] $storeIds
     * @return int[]
     */
    private function storeViewsFor(array $storeIds): array
    {
        if (!\in_array(0, $storeIds, true)) {
            return $storeIds;
        }

        $all = [];
        foreach ($this->storeManager->getStores() as $store) {
            $all[] = (int) $store->getId();
        }

        return array_values(array_unique(array_merge($all === [] ? [0] : $all, array_diff($storeIds, [0]))));
    }

    /**
     * The identifier of a CMS page.
     *
     * @param int $pageId
     * @return string
     */
    private function cmsIdentifier(int $pageId): string
    {
        $identifier = $this->cmsPageResource->getCmsPageIdentifierById((string) $pageId);

        return $identifier === false || $identifier === null ? '#' . $pageId : (string) $identifier;
    }
}

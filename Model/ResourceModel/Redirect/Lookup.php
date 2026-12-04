<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\ResourceModel\Redirect;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Every database read the matcher and the sitemap check need (PLAN-I §6.4, §6.10).
 *
 * The storefront asks on every request, so each read is one indexed query, and the matcher only
 * asks at all when the rule cache says the store view has rules for the stage. Rows come back
 * typed (ints as ints), because they are also what the compiled pattern index caches.
 *
 * A rule applies to a store view through `mageos_redirect_store`, where store 0 means every store
 * view; each row returned names the store link it came through, so the caller can rank a rule made
 * for the store view above one made for all of them. A rule linked to both comes back twice.
 *
 * @phpstan-type RuleRow array{
 *     redirect_id: int,
 *     request_path: string,
 *     target_type: string,
 *     target_path: string|null,
 *     target_entity_id: int|null,
 *     redirect_type: int,
 *     source: string,
 *     sort_order: int,
 *     store_id: int
 * }
 */
class Lookup extends AbstractDb
{
    /**
     * The `url_rewrite.entity_type` of each entity target type.
     */
    private const REWRITE_ENTITY_TYPES = [
        RedirectInterface::TARGET_TYPE_PRODUCT  => 'product',
        RedirectInterface::TARGET_TYPE_CATEGORY => 'category',
        RedirectInterface::TARGET_TYPE_CMS_PAGE => 'cms-page',
    ];

    /**
     * @param MetadataPool $metadataPool Knows the EAV link field (row_id under content staging)
     * @param EavConfig $eavConfig Attribute IDs, from the EAV cache
     * @param Context $context
     * @param string|null $connectionName
     */
    public function __construct(
        private readonly MetadataPool $metadataPool,
        private readonly EavConfig $eavConfig,
        Context $context,
        ?string $connectionName = null
    ) {
        parent::__construct($context, $connectionName);
    }

    /**
     * Initialise the main table and primary key.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init('mageos_redirect', 'redirect_id');
    }

    /**
     * Active exact rules for a stage in a store view whose request path is one of the candidates.
     *
     * Compared through the column's collation, so case-insensitively; the caller adds a byte-exact
     * check when the store view matches case-sensitively. Uses the `request_path` index.
     *
     * @param string[] $candidates Normalised request paths, `?query` included where there is one
     * @param int $storeId
     * @param bool $notFoundOnly The stage: true for not-found-only rules
     * @return mixed[]
     * @phpstan-return list<RuleRow>
     */
    public function findExact(array $candidates, int $storeId, bool $notFoundOnly): array
    {
        if ($candidates === []) {
            return [];
        }
        $select = $this->ruleSelect($storeId, $notFoundOnly, $this->ruleColumns())
            ->where('redirect.is_wildcard = ?', 0)
            ->where('redirect.request_path IN (?)', array_values(array_unique($candidates)));

        return $this->typed($this->connection()->fetchAll($select));
    }

    /**
     * Every active pattern rule for a stage in a store view; compiled once into the rule cache.
     *
     * Uses the (`is_wildcard`, `is_active`, `not_found_only`) index.
     *
     * @param int $storeId
     * @param bool $notFoundOnly The stage: true for not-found-only rules
     * @return mixed[]
     * @phpstan-return list<RuleRow>
     */
    public function findPatterns(int $storeId, bool $notFoundOnly): array
    {
        $select = $this->ruleSelect($storeId, $notFoundOnly, $this->ruleColumns())
            ->where('redirect.is_wildcard = ?', 1)
            ->order('redirect.redirect_id ASC');

        return $this->typed($this->connection()->fetchAll($select));
    }

    /**
     * Whether any active exact rule exists for a stage in a store view.
     *
     * Read once per store view and stage into the rule cache, so a store view without rules costs
     * the storefront no query at all.
     *
     * @param int $storeId
     * @param bool $notFoundOnly The stage: true for not-found-only rules
     * @return bool
     */
    public function hasExactRules(int $storeId, bool $notFoundOnly): bool
    {
        $select = $this->ruleSelect($storeId, $notFoundOnly, ['redirect_id'], [])
            ->where('redirect.is_wildcard = ?', 0)
            ->limit(1);

        return $this->connection()->fetchOne($select) !== false;
    }

    /**
     * The storefront path of a product, category or CMS page in a store view, if a visitor can reach it.
     *
     * Null when it is missing, switched off, or has no URL in that store view. One query: the
     * entity's own URL rewrite (never a category-path product URL, never a redirecting rewrite),
     * joined to its published state at that store view — products enabled and visible, categories
     * active and inside the store view's root category tree (as core's category page requires), CMS
     * pages active and assigned to the store view or to all.
     * A rewrite outlives the state of what it points at, which is why the join is needed.
     *
     * @param string $targetType RedirectInterface::TARGET_TYPE_PRODUCT, _CATEGORY or _CMS_PAGE
     * @param int $entityId
     * @param int $storeId
     * @return string|null The request path, relative to the store view's base URL
     */
    public function findEntityPath(string $targetType, int $entityId, int $storeId): ?string
    {
        if (!isset(self::REWRITE_ENTITY_TYPES[$targetType])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an entity target type.', $targetType));
        }
        $select = $this->connection()->select()
            ->from(['rewrite' => $this->getTable('url_rewrite')], ['request_path'])
            ->where('rewrite.entity_type = ?', self::REWRITE_ENTITY_TYPES[$targetType])
            ->where('rewrite.entity_id = ?', $entityId)
            ->where('rewrite.store_id = ?', $storeId)
            ->where('rewrite.redirect_type = ?', 0)
            // A product's category-path URLs carry the category in metadata; the own URL has none.
            ->where('rewrite.metadata IS NULL')
            // An admin's custom rewrite for the same entity loses to the generated one.
            ->order('rewrite.is_autogenerated DESC')
            ->order('rewrite.url_rewrite_id ASC')
            ->limit(1);
        $this->joinPublishedState($select, $targetType, $storeId);

        $path = $this->connection()->fetchOne($select);

        return \is_string($path) ? $path : null;
    }

    /**
     * Active rules for a stage in a store view, joined to the store link each came through.
     *
     * @param int $storeId
     * @param bool $notFoundOnly
     * @param string[] $columns Of the rule table
     * @param string[] $storeColumns Of the store link table
     * @return Select
     */
    private function ruleSelect(
        int $storeId,
        bool $notFoundOnly,
        array $columns,
        array $storeColumns = ['store_id']
    ): Select {
        return $this->connection()->select()
            ->from(['redirect' => $this->getMainTable()], $columns)
            ->join(
                ['redirect_store' => $this->getTable('mageos_redirect_store')],
                'redirect_store.redirect_id = redirect.redirect_id',
                $storeColumns
            )
            ->where('redirect.is_active = ?', 1)
            ->where('redirect.not_found_only = ?', $notFoundOnly ? 1 : 0)
            ->where('redirect_store.store_id IN (?)', [0, $storeId]);
    }

    /**
     * The rule columns a match needs to answer without reading the rule again.
     *
     * @return string[]
     */
    private function ruleColumns(): array
    {
        return [
            'redirect_id', 'request_path', 'target_type', 'target_path', 'target_entity_id', 'redirect_type', 'source',
            'sort_order',
        ];
    }

    /**
     * Restrict an entity rewrite select to an entity a visitor can reach in the store view.
     *
     * @param Select $select
     * @param string $targetType
     * @param int $storeId
     * @return void
     */
    private function joinPublishedState(Select $select, string $targetType, int $storeId): void
    {
        switch ($targetType) {
            case RedirectInterface::TARGET_TYPE_PRODUCT:
                $linkField = $this->linkField(ProductInterface::class);
                $select->join(
                    ['entity' => $this->getTable('catalog_product_entity')],
                    'entity.entity_id = rewrite.entity_id',
                    []
                );
                $this->requireEavValue(
                    $select,
                    'catalog_product_entity_int',
                    $linkField,
                    $this->attributeId(Product::ENTITY, 'status'),
                    'status',
                    $storeId,
                    [Status::STATUS_ENABLED]
                );
                $this->requireEavValue(
                    $select,
                    'catalog_product_entity_int',
                    $linkField,
                    $this->attributeId(Product::ENTITY, 'visibility'),
                    'visibility',
                    $storeId,
                    [Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_IN_SEARCH, Visibility::VISIBILITY_BOTH]
                );
                break;

            case RedirectInterface::TARGET_TYPE_CATEGORY:
                $select->join(
                    ['entity' => $this->getTable('catalog_category_entity')],
                    'entity.entity_id = rewrite.entity_id',
                    []
                );
                // Core shows a category page only for a category in the store view's root tree
                // (Catalog\Helper\Category::canShow() -> ResourceModel\Category::isInRootCategoryList():
                // the store's root category is among the category's parent IDs). A rewrite exists for a
                // category saved at a store view's scope whatever its tree, so check the path: strictly
                // under the root, which therefore never has a page itself. A group's root of
                // ROOT_CATEGORY_ID (0, a group with no root of its own, e.g. the admin group) is core's
                // "the tree root", TREE_ROOT_ID (1), whose path is just `1`: every category is under it.
                $connection = $this->connection();
                $select->join(
                    ['store_view' => $this->getTable('store')],
                    $connection->quoteInto('store_view.store_id = ?', $storeId),
                    []
                )->join(
                    ['store_group' => $this->getTable('store_group')],
                    'store_group.group_id = store_view.group_id',
                    []
                )->join(
                    ['root' => $this->getTable('catalog_category_entity')],
                    $connection->quoteInto(
                        'root.entity_id = IF(store_group.root_category_id = ?, ',
                        Category::ROOT_CATEGORY_ID
                    ) . $connection->quote(Category::TREE_ROOT_ID) . ', store_group.root_category_id)',
                    []
                )->where("entity.path LIKE CONCAT(root.path, '/%')");
                $this->requireEavValue(
                    $select,
                    'catalog_category_entity_int',
                    $this->linkField(CategoryInterface::class),
                    $this->attributeId(Category::ENTITY, 'is_active'),
                    'is_active',
                    $storeId,
                    [1]
                );
                break;

            default:
                // CMS pages keep their state in flat columns, and their store views in their own
                // table, where 0 means every store view.
                $linkField = $this->linkField(PageInterface::class);
                $pageStores = $this->connection()->select()
                    ->from(['page_store' => $this->getTable('cms_page_store')], [new \Zend_Db_Expr('1')])
                    ->where('page_store.' . $linkField . ' = entity.' . $linkField)
                    ->where('page_store.store_id IN (?)', [0, $storeId]);
                $select->join(
                    ['entity' => $this->getTable('cms_page')],
                    'entity.page_id = rewrite.entity_id',
                    []
                )
                    ->where('entity.is_active = ?', 1)
                    // The subquery is assembled into the condition, unquoted: EXISTS (SELECT …).
                    ->where(\sprintf('EXISTS (%s)', $pageStores->assemble()));
        }
    }

    /**
     * Require an EAV attribute's value at the store view to be one of the accepted values.
     *
     * The store view's value wins, store 0's is the fallback: the same fallback the storefront applies.
     *
     * @param Select $select
     * @param string $table EAV value table
     * @param string $linkField The entity table's link field
     * @param int $attributeId
     * @param string $alias Unique per attribute within the select
     * @param int $storeId
     * @param int[] $accepted
     * @return void
     */
    private function requireEavValue(
        Select $select,
        string $table,
        string $linkField,
        int $attributeId,
        string $alias,
        int $storeId,
        array $accepted
    ): void {
        $connection = $this->connection();
        $default    = $alias . '_default';
        $store      = $alias . '_store';
        $join       = static fn (string $as): string => $as . '.' . $linkField . ' = entity.' . $linkField
            . ' AND ' . $as . '.attribute_id = ' . $attributeId;

        $select->joinLeft(
            [$default => $this->getTable($table)],
            $join($default) . ' AND ' . $default . '.store_id = 0',
            []
        )->joinLeft(
            [$store => $this->getTable($table)],
            $join($store) . $connection->quoteInto(' AND ' . $store . '.store_id = ?', $storeId),
            []
        )->where('COALESCE(' . $store . '.value, ' . $default . '.value) IN (?)', $accepted);
    }

    /**
     * The column an entity's EAV and store tables key on: entity_id, or row_id under content staging.
     *
     * @param string $entityInterface
     * @return string
     */
    private function linkField(string $entityInterface): string
    {
        return $this->metadataPool->getMetadata($entityInterface)->getLinkField();
    }

    /**
     * An attribute's numeric ID, which the EAV value tables are keyed by.
     *
     * @param string $entityType
     * @param string $attributeCode
     * @return int
     */
    private function attributeId(string $entityType, string $attributeCode): int
    {
        return (int) $this->eavConfig->getAttribute($entityType, $attributeCode)->getAttributeId();
    }

    /**
     * Rule rows with their numeric columns as ints.
     *
     * @param mixed[] $rows
     * @phpstan-param array<int, array<string, mixed>> $rows
     * @return mixed[]
     * @phpstan-return list<RuleRow>
     */
    private function typed(array $rows): array
    {
        $typed = [];
        foreach ($rows as $row) {
            $typed[] = [
                'redirect_id'      => (int) $row['redirect_id'],
                'request_path'     => (string) $row['request_path'],
                'target_type'      => (string) $row['target_type'],
                'target_path'      => $row['target_path'] === null ? null : (string) $row['target_path'],
                'target_entity_id' => $row['target_entity_id'] === null ? null : (int) $row['target_entity_id'],
                'redirect_type'    => (int) $row['redirect_type'],
                'source'           => (string) $row['source'],
                'sort_order'       => (int) $row['sort_order'],
                'store_id'         => (int) $row['store_id'],
            ];
        }

        return $typed;
    }

    /**
     * The resource's connection, or a failure that names it.
     *
     * AbstractDb::getConnection() answers false when the connection isn't configured; every read
     * here needs one, so that is a deployment fault to report, not a case to fall back from.
     *
     * @throws \RuntimeException
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        $connection = $this->getConnection();
        if (!$connection instanceof AdapterInterface) {
            throw new \RuntimeException(\sprintf(
                'MageOS_Redirect: no database connection named "%s" is configured, so %s cannot read the rules.',
                (string) $this->connectionName,
                static::class
            ));
        }

        return $connection;
    }
}

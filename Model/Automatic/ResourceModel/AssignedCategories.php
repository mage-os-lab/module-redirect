<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * The categories products are assigned to, with what CategoryChooser ranks them by (PLAN-I §6.8):
 * tree level, then the category's position in the category tree, then its ID. (Not the product's
 * position inside the category, which is link.position.)
 *
 * One query for any number of products. Whether a category is reachable in a store view is not
 * decided here: Lookup::findEntityPath() decides that for every category target, so the chooser and
 * the matcher can't disagree.
 */
class AssignedCategories extends AbstractDb
{
    /**
     * Initialise on the product-category link table.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init('catalog_category_product', 'entity_id');
    }

    /**
     * Each product's assigned categories, deepest first.
     *
     * Ordered by tree level (deepest first), then the category's own position in the category tree
     * (lowest first: what the admin tree orders siblings by), then category ID (lowest first): the
     * tie-breaks of §6.8. A product with none is absent.
     *
     * @param int[] $productIds
     * @return int[][] Product ID => category IDs, best first
     * @phpstan-return array<int, list<int>>
     */
    public function findByProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if ($productIds === []) {
            return [];
        }
        $connection = $this->connection();
        $select     = $connection->select()
            ->from(['link' => $this->getMainTable()], ['product_id', 'category_id'])
            ->join(
                ['category' => $this->getTable('catalog_category_entity')],
                'category.entity_id = link.category_id',
                []
            )
            ->where('link.product_id IN (?)', $productIds)
            ->order('category.level DESC')
            ->order('category.position ASC')
            ->order('category.entity_id ASC');

        $found = [];
        foreach ($connection->fetchAll($select) as $row) {
            $found[(int) $row['product_id']][] = (int) $row['category_id'];
        }

        return $found;
    }

    /**
     * The database connection.
     *
     * AbstractDb::getConnection() answers false when none is configured, which is a deployment
     * fault to report, not a case to fall back from.
     *
     * @throws \RuntimeException
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        $connection = $this->getConnection();
        if (!$connection instanceof AdapterInterface) {
            throw new \RuntimeException(\sprintf(
                'MageOS_Redirect: no database connection named "%s" is configured, so %s cannot read.',
                (string) $this->connectionName,
                static::class
            ));
        }

        return $connection;
    }
}

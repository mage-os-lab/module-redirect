<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;

/**
 * Which request paths already have a rule in a store view (PLAN-I §6.8: "unless a rule already
 * exists for that path and store").
 *
 * Any rule counts, whatever its source, stage or state, and one made for all store views covers
 * every store view. Paths compare through the column's collation, so case-insensitively by default,
 * as the rules' own uniqueness does.
 */
class ExistingRules extends AbstractDb
{
    /**
     * Initialise on the rule table.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init('mageos_redirect', 'redirect_id');
    }

    /**
     * The given paths that a rule already covers in the store view.
     *
     * @param string[] $paths As stored (PathNormaliser::normalise())
     * @param int $storeId
     * @return string[] A subset of the given paths, as the rules store them
     */
    public function findCovered(array $paths, int $storeId): array
    {
        $paths = array_values(array_unique($paths));
        if ($paths === []) {
            return [];
        }
        $connection = $this->connection();
        $select     = $connection->select()
            ->distinct()
            ->from(['redirect' => $this->getMainTable()], ['request_path'])
            ->join(
                ['store_link' => $this->getTable(RedirectResource::STORE_TABLE)],
                'store_link.redirect_id = redirect.redirect_id',
                []
            )
            ->where('redirect.request_path IN (?)', $paths)
            ->where('store_link.store_id IN (?)', [0, $storeId]);

        return array_map('strval', $connection->fetchCol($select));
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

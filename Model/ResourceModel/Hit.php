<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Writes the hit counters in `mageos_redirect_hit` (PLAN-I §6.11).
 *
 * The counters live apart from the rule row so that serving a rule never changes it: no `updated_at`
 * moves and no cache is cleaned. Reading the totals back is the rule resource model's
 * (Redirect::joinHitTotals()); this class only counts, and only through Hit\Recorder.
 */
class Hit extends AbstractDb
{
    public const TABLE = 'mageos_redirect_hit';

    /**
     * Initialise the table; its primary key is (`redirect_id`, `store_id`).
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(self::TABLE, RedirectInterface::REDIRECT_ID);
    }

    /**
     * Count one hit on a rule in a store view.
     *
     * One statement, no read: the first hit inserts the row with 1, every later one adds 1 and moves
     * `last_hit_at` in the same statement, so two requests at once can't lose a count. They do queue
     * on the row's lock for the length of one write.
     *
     * @param int $redirectId
     * @param int $storeId The store view that served the response
     * @param string $hitAt UTC, `Y-m-d H:i:s`
     * @throws \Exception The write failed; Hit\Recorder logs it and carries on
     * @return void
     */
    public function increment(int $redirectId, int $storeId, string $hitAt): void
    {
        $this->connection()->insertOnDuplicate(
            $this->getMainTable(),
            [
                'redirect_id' => $redirectId,
                'store_id'    => $storeId,
                'hits'        => 1,
                'last_hit_at' => $hitAt,
            ],
            [
                'hits'        => new \Zend_Db_Expr('hits + 1'),
                'last_hit_at' => 'last_hit_at',
            ]
        );
    }

    /**
     * The connection, or a loud failure when none is configured.
     *
     * @throws \RuntimeException
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        $connection = $this->getConnection();
        if (!$connection instanceof AdapterInterface) {
            throw new \RuntimeException(\sprintf(
                'MageOS_Redirect: no database connection named "%s" is configured, so %s cannot reach its'
                . ' tables.',
                (string) $this->connectionName,
                static::class
            ));
        }

        return $connection;
    }
}

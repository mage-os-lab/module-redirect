<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\RulesChange;

/**
 * The two statements an expiry run needs (PLAN-I §6.11): which active rules are past due, and
 * deactivating a batch of them.
 *
 * The deactivation is one UPDATE per batch, not a model save per rule: a run can touch thousands of
 * rules, and a collection-loaded model's save would write back every field it holds. `updated_at`
 * is set in the statement, because a raw UPDATE doesn't get it from the resource model's save.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class Expiry extends AbstractDb
{
    /**
     * @param Context $context
     * @param Redirect $redirectResource Reads the rules' store views
     * @param string|null $connectionName
     */
    public function __construct(
        Context $context,
        private readonly Redirect $redirectResource,
        $connectionName = null
    ) {
        parent::__construct($context, $connectionName);
    }

    /**
     * Initialise the rule table.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(Redirect::MAIN_TABLE, RedirectInterface::REDIRECT_ID);
    }

    /**
     * The next batch of active rules whose expiry time has passed, lowest ID first.
     *
     * Each comes back as the change event's RuleState (the rule as it is now, active). Matching
     * ignores the expiry time, so this is the only place the clock is read. Rows already
     * deactivated, and rules without an expiry, never appear.
     *
     * @param string $now UTC, `Y-m-d H:i:s`; a rule expiring at exactly this time is due
     * @param int $limit
     * @return mixed[][] Rule ID => state
     * @phpstan-return array<int, RuleState>
     */
    public function fetchDue(string $now, int $limit): array
    {
        $connection = $this->connection();
        $rows       = $connection->fetchAll(
            $connection->select()
                ->from($this->getMainTable(), [
                    RedirectInterface::REDIRECT_ID,
                    RedirectInterface::REQUEST_PATH,
                    Redirect::IS_WILDCARD,
                    Redirect::LITERAL_PREFIX,
                    RedirectInterface::NOT_FOUND_ONLY,
                    RedirectInterface::IS_ACTIVE,
                ])
                ->where('is_active = ?', 1)
                ->where('expires_at IS NOT NULL')
                ->where('expires_at <= ?', $now)
                ->order('redirect_id ASC')
                ->limit($limit)
        );
        if ($rows === []) {
            return [];
        }

        $storeIds = $this->redirectResource->lookupStoreIds(
            array_map(static fn (array $row): int => (int) $row[RedirectInterface::REDIRECT_ID], $rows)
        );
        $due = [];
        foreach ($rows as $row) {
            $redirectId = (int) $row[RedirectInterface::REDIRECT_ID];
            $due[$redirectId] = [
                'request_path'   => (string) $row[RedirectInterface::REQUEST_PATH],
                'store_ids'      => $storeIds[$redirectId] ?? [],
                'is_wildcard'    => (bool) $row[Redirect::IS_WILDCARD],
                'literal_prefix' => (string) $row[Redirect::LITERAL_PREFIX],
                'not_found_only' => (bool) $row[RedirectInterface::NOT_FOUND_ONLY],
                'is_active'      => (bool) $row[RedirectInterface::IS_ACTIVE],
            ];
        }

        return $due;
    }

    /**
     * Deactivate a batch of rules with one UPDATE.
     *
     * The statement repeats the conditions that made the rules due. A rule saved with a new date
     * between the read and this write is therefore left alone rather than deactivated on stale
     * information; the caller sees it in a smaller count. The expiry date itself is kept, so the
     * grid's Expired filter still finds the rule.
     *
     * @param int[] $redirectIds
     * @param string $now UTC, `Y-m-d H:i:s`: the run's clock, also written as `updated_at`
     * @return int How many rules were deactivated
     */
    public function deactivate(array $redirectIds, string $now): int
    {
        if ($redirectIds === []) {
            return 0;
        }

        return (int) $this->connection()->update(
            $this->getMainTable(),
            [RedirectInterface::IS_ACTIVE => 0, RedirectInterface::UPDATED_AT => $now],
            [
                'redirect_id IN (?)' => array_map('intval', $redirectIds),
                'is_active = ?'      => 1,
                'expires_at <= ?'    => $now,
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

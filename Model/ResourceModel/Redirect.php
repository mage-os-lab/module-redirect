<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\ResourceModel;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\RulesChange;

/**
 * Stores redirect rules: the rule row, the store views it applies to, and its read-only hit totals.
 *
 * Everything a save derives is decided here, so it holds however a rule is saved — the repository,
 * an import, a mass action:
 * - the stored form of the path, and whether it is a pattern and its literal prefix
 *   (Redirect\PathNormaliser);
 * - the store links in `mageos_redirect_store`, replaced on save;
 * - `created_at` on insert and `updated_at` on every save, set explicitly: a rule loaded through a
 *   collection has no stored data, so its UPDATE writes back every field it holds, and a column
 *   left to the database would be written back unchanged;
 * - the read-only fields (`hits`, `last_hit_at`, `created_at`) put back to what is stored, so a
 *   value a caller sent is ignored and the saved model tells the truth;
 * - uniqueness: one rule per request path, store view and source (findRedirectIdsByPath());
 * - the rule's entry for the change event, left on the model under RulesChange::MODEL_DATA_KEY
 *   (PLAN-I §6.13). `before` is read from the database by ID, whatever loaded the model, because a
 *   collection-loaded model's original data can't be trusted; `after` is the saved state.
 *
 * Hit totals are read here and never written: `mageos_redirect_hit` belongs to the hit recorder.
 *
 * Validation of the fields themselves is Redirect\Validator's, which the repository runs first.
 *
 * @phpstan-import-type RuleState from RulesChange
 * @phpstan-import-type RuleChange from RulesChange
 */
class Redirect extends AbstractDb
{
    public const MAIN_TABLE  = 'mageos_redirect';
    public const STORE_TABLE = 'mageos_redirect_store';
    public const HIT_TABLE   = 'mageos_redirect_hit';

    /**
     * Columns the resource model derives from the path on save; not part of the Data interface.
     */
    public const IS_WILDCARD    = 'is_wildcard';
    public const LITERAL_PREFIX = 'literal_prefix';

    /**
     * The alias the hit totals are joined under, for filters and sorting on `hits` and `last_hit_at`.
     */
    public const HIT_TOTALS_ALIAS = 'hit_totals';

    /**
     * @param Context $context
     * @param PathNormaliser $pathNormaliser
     * @param DateTime $dateTime
     * @param string|null $connectionName
     */
    public function __construct(
        Context $context,
        private readonly PathNormaliser $pathNormaliser,
        private readonly DateTime $dateTime,
        $connectionName = null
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
        $this->_init(self::MAIN_TABLE, RedirectInterface::REDIRECT_ID);
    }

    /**
     * The IDs of rules with this stored path and source that apply to any of the given store views.
     *
     * The one query behind the uniqueness rule (one rule per request path, store view and source)
     * and behind the by-path REST calls, which must find exactly the rule uniqueness protects.
     * Store views compare as exact IDs: 0 (all store views) is a value of its own, so a rule for 0
     * and a rule for 1 on the same path coexist, and the store view 1 rule wins there (PLAN-I §6.4).
     * Paths compare through the column's collation, so case-insensitively by default.
     *
     * @param string $requestPath As stored: the output of PathNormaliser::normalise()
     * @param string $source
     * @param int[] $storeIds
     * @param int|null $excludeRedirectId The rule being saved, which can't conflict with itself
     * @return int[][] Rule ID => which of the given store views it applies to; both in ascending order
     * @phpstan-return array<int, list<int>>
     */
    public function findRedirectIdsByPath(
        string $requestPath,
        string $source,
        array $storeIds,
        ?int $excludeRedirectId = null
    ): array {
        $storeIds = $this->uniqueStoreIds($storeIds);
        if ($storeIds === []) {
            return [];
        }

        $connection = $this->connection();
        $select     = $connection->select()
            ->from(['main_table' => $this->getMainTable()], [RedirectInterface::REDIRECT_ID])
            ->join(
                ['store_link' => $this->getTable(self::STORE_TABLE)],
                'store_link.redirect_id = main_table.redirect_id',
                ['store_id']
            )
            ->where('main_table.request_path = ?', $requestPath)
            ->where('main_table.source = ?', $source)
            ->where('store_link.store_id IN (?)', $storeIds)
            ->order(['main_table.redirect_id ASC', 'store_link.store_id ASC']);
        if ($excludeRedirectId !== null) {
            $select->where('main_table.redirect_id <> ?', $excludeRedirectId);
        }

        $found = [];
        foreach ($connection->fetchAll($select) as $row) {
            $found[(int) $row[RedirectInterface::REDIRECT_ID]][] = (int) $row['store_id'];
        }

        return $found;
    }

    /**
     * The store views each rule applies to, in one query for any number of rules.
     *
     * The collection calls this once per page it loads; a rule loaded on its own calls it once.
     *
     * @param int[] $redirectIds
     * @return int[][] Rule ID => its store view IDs, ascending; a rule with no store views is absent
     * @phpstan-return array<int, list<int>>
     */
    public function lookupStoreIds(array $redirectIds): array
    {
        if ($redirectIds === []) {
            return [];
        }

        $connection = $this->connection();
        $select     = $connection->select()
            ->from($this->getTable(self::STORE_TABLE), [RedirectInterface::REDIRECT_ID, 'store_id'])
            ->where('redirect_id IN (?)', array_map('intval', $redirectIds))
            ->order(['redirect_id ASC', 'store_id ASC']);

        $storeIds = [];
        foreach ($connection->fetchAll($select) as $row) {
            $storeIds[(int) $row[RedirectInterface::REDIRECT_ID]][] = (int) $row['store_id'];
        }

        return $storeIds;
    }

    /**
     * Join each rule's hit totals to a select over the rule table.
     *
     * `hits` is the sum across store views, 0 when never served; `last_hit_at` the latest, UTC,
     * null when never served.
     *
     * The one definition of the totals, used by a load by ID, by the collection and by the state
     * read before a save. They are joined from an aggregate of `mageos_redirect_hit` rather than
     * stored on the rule, so counting a hit never touches the rule row (PLAN-I §6.11). Given a
     * rule ID, the aggregate covers that rule only.
     *
     * @param Select $select A select over the rule table
     * @param string $ruleAlias The rule table's alias (or name) in that select
     * @param int|null $redirectId Narrow the aggregate to one rule
     * @return Select The same select
     */
    public function joinHitTotals(Select $select, string $ruleAlias, ?int $redirectId = null): Select
    {
        $totals = $this->connection()->select()
            ->from($this->getTable(self::HIT_TABLE), [
                RedirectInterface::REDIRECT_ID,
                RedirectInterface::HITS        => new \Zend_Db_Expr('SUM(hits)'),
                RedirectInterface::LAST_HIT_AT => new \Zend_Db_Expr('MAX(last_hit_at)'),
            ])
            ->group(RedirectInterface::REDIRECT_ID);
        if ($redirectId !== null) {
            $totals->where('redirect_id = ?', $redirectId);
        }

        $select->joinLeft(
            [self::HIT_TOTALS_ALIAS => $totals],
            self::HIT_TOTALS_ALIAS . '.redirect_id = ' . $ruleAlias . '.redirect_id',
            [
                RedirectInterface::HITS        => $this->hitsExpression(),
                RedirectInterface::LAST_HIT_AT => $this->lastHitAtExpression(),
            ]
        );

        return $select;
    }

    /**
     * The `hits` total as a filterable, sortable expression.
     *
     * For a select joined by joinHitTotals().
     *
     * @return \Zend_Db_Expr
     */
    public function hitsExpression(): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr('IFNULL(' . self::HIT_TOTALS_ALIAS . '.hits, 0)');
    }

    /**
     * The `last_hit_at` total as a filterable, sortable expression.
     *
     * For a select joined by joinHitTotals().
     *
     * @return \Zend_Db_Expr
     */
    public function lastHitAtExpression(): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(self::HIT_TOTALS_ALIAS . '.last_hit_at');
    }

    /**
     * Load the rule with its hit totals, in the same query as its row.
     *
     * @param string $field
     * @param mixed $value
     * @param AbstractModel $object
     * @return Select
     */
    protected function _getLoadSelect($field, $value, $object)
    {
        $select = parent::_getLoadSelect($field, $value, $object);
        $byId   = $field === $this->getIdFieldName() && is_numeric($value);

        return $this->joinHitTotals($select, $this->getMainTable(), $byId ? (int) $value : null);
    }

    /**
     * Add the store views to a loaded rule.
     *
     * @param AbstractModel $object
     * @return $this
     */
    protected function _afterLoad(AbstractModel $object)
    {
        $redirectId = $object->getId();
        if ($redirectId !== null) {
            $object->setData(
                RedirectInterface::STORE_IDS,
                $this->lookupStoreIds([(int) $redirectId])[(int) $redirectId] ?? []
            );
        }

        return parent::_afterLoad($object);
    }

    /**
     * Derive what a save stores, refuse a duplicate, and record the rule's state before the save.
     *
     * An update fills any field the model doesn't hold from the stored row, so a model carrying
     * only the fields to change (an ID and is_active, say) changes only those; an insert fills
     * them with the column defaults the model's getters report.
     *
     * @param AbstractModel $object
     * @throws InputException The rule duplicates another's path, store view and source
     * @throws NoSuchEntityException The model has an ID that no stored rule has
     * @return $this
     */
    protected function _beforeSave(AbstractModel $object)
    {
        $redirect   = $this->redirect($object);
        $redirectId = $redirect->getRedirectId();
        $stored     = $redirectId === null ? null : $this->readStored($redirectId);
        if ($redirectId !== null && $stored === null) {
            throw NoSuchEntityException::singleField(RedirectInterface::REDIRECT_ID, $redirectId);
        }
        if ($redirectId === null && $object->getId() !== null) {
            // An empty ID, as a new-rule form posts it, would otherwise make AbstractDb update a row
            // that doesn't exist instead of inserting.
            $object->setId(null);
        }

        $now = $this->dateTime->gmtDate();
        if ($stored === null) {
            $this->fillDefaults($redirect);
            $object->setData(RedirectInterface::CREATED_AT, $now);
            $object->setData(RedirectInterface::HITS, 0);
            $object->setData(RedirectInterface::LAST_HIT_AT, null);
        } else {
            $this->fillFromStored($object, $stored['row'], $stored['store_ids']);
            foreach ([RedirectInterface::CREATED_AT, RedirectInterface::HITS, RedirectInterface::LAST_HIT_AT] as $key) {
                $object->setData($key, $stored['row'][$key] ?? null);
            }
        }
        $object->setData(RedirectInterface::UPDATED_AT, $now);

        $path = $this->pathNormaliser->normalise($redirect->getRequestPath());
        $object->setData(RedirectInterface::REQUEST_PATH, $path);
        $object->setData(self::IS_WILDCARD, $this->pathNormaliser->isWildcard($path) ? 1 : 0);
        $object->setData(self::LITERAL_PREFIX, $this->pathNormaliser->literalPrefix($path));
        // A cleared form field posts '', which a datetime column would refuse or store as zeros.
        $object->setData(RedirectInterface::EXPIRES_AT, $redirect->getExpiresAt());
        $redirect->setStoreIds($this->uniqueStoreIds($redirect->getStoreIds()));

        $this->assertUnique($path, $redirect->getSource(), $redirect->getStoreIds(), $redirectId);

        $object->setData(RulesChange::MODEL_DATA_KEY, [
            'redirect_id' => (int) $redirectId,
            'before'      => $stored === null ? null : $this->state($stored['row'], $stored['store_ids']),
            'after'       => null,
        ]);

        return parent::_beforeSave($object);
    }

    /**
     * Write the store links and complete the rule's change entry with its saved state.
     *
     * @param AbstractModel $object
     * @return $this
     */
    protected function _afterSave(AbstractModel $object)
    {
        $redirect   = $this->redirect($object);
        $redirectId = (int) $redirect->getRedirectId();
        $storeIds   = $redirect->getStoreIds();
        $before     = $this->pendingBefore($object);

        if ($before === null || $before['store_ids'] !== $storeIds) {
            $this->replaceStoreLinks($redirectId, $storeIds);
        }

        $object->setData(RulesChange::MODEL_DATA_KEY, [
            'redirect_id' => $redirectId,
            'before'      => $before,
            'after'       => $this->state($object->getData(), $storeIds),
        ]);

        return parent::_afterSave($object);
    }

    /**
     * Record the rule's state before it is deleted; its store links and hits go with it (CASCADE).
     *
     * @param AbstractModel $object
     * @return $this
     */
    protected function _beforeDelete(AbstractModel $object)
    {
        $redirectId = (int) $object->getId();
        $stored     = $redirectId > 0 ? $this->readStored($redirectId) : null;

        $object->setData(RulesChange::MODEL_DATA_KEY, [
            'redirect_id' => $redirectId,
            'before'      => $stored === null ? null : $this->state($stored['row'], $stored['store_ids']),
            'after'       => null,
        ]);

        return parent::_beforeDelete($object);
    }

    /**
     * A rule's row, hit totals and store views as stored, in one query.
     *
     * Null when there is no such rule.
     *
     * @param int $redirectId
     * @return mixed[]|null
     * @phpstan-return array{row: array<string, mixed>, store_ids: list<int>}|null
     */
    private function readStored(int $redirectId): ?array
    {
        $connection = $this->connection();
        $select     = $connection->select()
            ->from(['main_table' => $this->getMainTable()])
            ->joinLeft(
                ['store_link' => $this->getTable(self::STORE_TABLE)],
                'store_link.redirect_id = main_table.redirect_id',
                ['link_store_id' => 'store_link.store_id']
            )
            ->where('main_table.redirect_id = ?', $redirectId)
            ->order('store_link.store_id ASC');
        $this->joinHitTotals($select, 'main_table', $redirectId);

        $rows = $connection->fetchAll($select);
        if ($rows === []) {
            return null;
        }

        $storeIds = [];
        foreach ($rows as $row) {
            if ($row['link_store_id'] !== null) {
                $storeIds[] = (int) $row['link_store_id'];
            }
        }
        /** @var array<string, mixed> $row */
        $row = $rows[0];
        unset($row['link_store_id']);

        return ['row' => $row, 'store_ids' => $storeIds];
    }

    /**
     * On insert, store the column defaults the model's getters report for the fields not given.
     *
     * Written out rather than left to the database, so the saved model and its change entry hold
     * what the row holds.
     *
     * @param RedirectInterface $redirect
     * @return void
     */
    private function fillDefaults(RedirectInterface $redirect): void
    {
        $redirect->setTargetType($redirect->getTargetType());
        $redirect->setRedirectType($redirect->getRedirectType());
        $redirect->setNotFoundOnly($redirect->getNotFoundOnly());
        $redirect->setIsActive($redirect->getIsActive());
        $redirect->setSource($redirect->getSource());
        $redirect->setSortOrder($redirect->getSortOrder());
        $redirect->setStoreIds($redirect->getStoreIds());
    }

    /**
     * On update, take every field the model doesn't hold from the stored row.
     *
     * A field the model holds as null (an `expires_at` cleared on purpose) is kept as null.
     *
     * @param AbstractModel $object
     * @param mixed[] $row
     * @param int[] $storeIds
     * @phpstan-param array<string, mixed> $row
     * @return void
     */
    private function fillFromStored(AbstractModel $object, array $row, array $storeIds): void
    {
        foreach ($row as $key => $value) {
            if (!$object->hasData($key)) {
                $object->setData($key, $value);
            }
        }
        if (!$object->hasData(RedirectInterface::STORE_IDS)) {
            $object->setData(RedirectInterface::STORE_IDS, $storeIds);
        }
    }

    /**
     * Refuse a rule whose path and source another rule already has in one of its store views.
     *
     * Checked here, like CMS page identifiers, because uniqueness spans the rule table and its store
     * links, which no index can express.
     *
     * @param string $requestPath As stored
     * @param string $source
     * @param int[] $storeIds
     * @param int|null $redirectId
     * @throws InputException
     * @return void
     */
    private function assertUnique(string $requestPath, string $source, array $storeIds, ?int $redirectId): void
    {
        $conflicts = $this->findRedirectIdsByPath($requestPath, $source, $storeIds, $redirectId);
        if ($conflicts === []) {
            return;
        }

        $described = [];
        foreach ($conflicts as $conflictId => $conflictStoreIds) {
            $described[] = __('rule %1 (stores %2)', $conflictId, implode(', ', $conflictStoreIds))->render();
        }

        throw new InputException(__(
            'A rule for "request_path" "%1" with "source" "%2" already exists: %3. Edit that rule, or'
            . ' choose other stores.',
            $requestPath,
            $source,
            implode('; ', $described)
        ));
    }

    /**
     * Make the rule's store links exactly the given store views.
     *
     * @param int $redirectId
     * @param int[] $storeIds
     * @return void
     */
    private function replaceStoreLinks(int $redirectId, array $storeIds): void
    {
        $connection = $this->connection();
        $table      = $this->getTable(self::STORE_TABLE);

        $where = ['redirect_id = ?' => $redirectId];
        if ($storeIds !== []) {
            $where['store_id NOT IN (?)'] = $storeIds;
        }
        $connection->delete($table, $where);

        if ($storeIds === []) {
            return;
        }
        $rows = [];
        foreach ($storeIds as $storeId) {
            $rows[] = [RedirectInterface::REDIRECT_ID => $redirectId, 'store_id' => $storeId];
        }
        $connection->insertOnDuplicate($table, $rows, ['store_id']);
    }

    /**
     * A rule's state in the change event's shape.
     *
     * @param mixed[] $fields The rule's row, or its saved model's data
     * @param int[] $storeIds
     * @phpstan-param array<string, mixed> $fields
     * @return mixed[]
     * @phpstan-return RuleState
     */
    private function state(array $fields, array $storeIds): array
    {
        return [
            'request_path'   => (string) ($fields[RedirectInterface::REQUEST_PATH] ?? ''),
            'store_ids'      => array_values(array_map('intval', $storeIds)),
            'is_wildcard'    => (bool) ($fields[self::IS_WILDCARD] ?? false),
            'literal_prefix' => (string) ($fields[self::LITERAL_PREFIX] ?? ''),
            'not_found_only' => (bool) ($fields[RedirectInterface::NOT_FOUND_ONLY] ?? false),
            'is_active'      => (bool) ($fields[RedirectInterface::IS_ACTIVE] ?? false),
        ];
    }

    /**
     * The `before` state _beforeSave() left on the model, for _afterSave() to complete.
     *
     * @param AbstractModel $object
     * @return mixed[]|null
     * @phpstan-return RuleState|null
     */
    private function pendingBefore(AbstractModel $object): ?array
    {
        $entry = $object->getData(RulesChange::MODEL_DATA_KEY);
        if (!\is_array($entry) || !\is_array($entry['before'] ?? null)) {
            return null;
        }
        /** @phpstan-var RuleState $before */
        $before = $entry['before'];

        return $before;
    }

    /**
     * Store view IDs as integers, each once, ascending.
     *
     * @param mixed[] $storeIds
     * @return int[]
     * @phpstan-return list<int>
     */
    private function uniqueStoreIds(array $storeIds): array
    {
        $unique = array_values(array_unique(array_map('intval', $storeIds)));
        sort($unique);

        return $unique;
    }

    /**
     * The model as a rule; this resource model stores nothing else.
     *
     * @param AbstractModel $object
     * @throws \InvalidArgumentException
     * @return RedirectInterface
     */
    private function redirect(AbstractModel $object): RedirectInterface
    {
        if (!$object instanceof RedirectInterface) {
            throw new \InvalidArgumentException(\sprintf(
                '%s stores %s models only; %s given.',
                self::class,
                RedirectInterface::class,
                $object::class
            ));
        }

        return $object;
    }

    /**
     * The resource's connection, or a failure that names the missing one.
     *
     * AbstractDb::getConnection() returns false when the connection is not configured; every query
     * here needs one, so false is a deployment fault, reported where it happens rather than as a
     * call on a boolean further down.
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

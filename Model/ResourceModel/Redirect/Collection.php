<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\ResourceModel\Redirect;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Redirect as RedirectModel;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;

/**
 * Redirect rules, with their store views and hit totals.
 *
 * What the repository's getList(), the admin grid and the exporter read:
 * - every item carries `store_ids`, loaded for the whole page in one query;
 * - every row carries `hits` (the sum across store views, 0 when never served) and `last_hit_at`
 *   (the latest, UTC), joined from `mageos_redirect_hit`; both can be filtered and sorted on like
 *   a column, so the rules nobody reaches can be found (`hits` eq 0);
 * - `store_id` is a filter on the store views a rule applies to: addStoreFilter(), or
 *   addFieldToFilter('store_id', …) with `eq`, `in`, `neq` or `nin`. Store view IDs are exact: 0
 *   finds the rules for all store views, not every rule.
 */
class Collection extends AbstractCollection
{
    /**
     * The filter field for the store views a rule applies to (a rule has no `store_id` column).
     */
    public const STORE_FILTER_FIELD = 'store_id';

    /**
     * The conditions the store filter understands, each meaning "linked to" or "not linked to".
     */
    private const STORE_CONDITIONS = ['eq' => true, 'in' => true, 'neq' => false, 'nin' => false];

    /**
     * @var string
     */
    protected $_idFieldName = RedirectInterface::REDIRECT_ID;

    /**
     * Initialise the model and resource model.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(RedirectModel::class, RedirectResource::class);
    }

    /**
     * Join the hit totals, and map the fields a join would otherwise make ambiguous.
     *
     * @return $this
     */
    protected function _initSelect()
    {
        parent::_initSelect();
        $resource = $this->redirectResource();
        $resource->joinHitTotals($this->getSelect(), 'main_table');

        $this->_map['fields'][RedirectInterface::REDIRECT_ID] = 'main_table.' . RedirectInterface::REDIRECT_ID;
        $this->_map['fields'][RedirectInterface::HITS]        = $resource->hitsExpression();
        $this->_map['fields'][RedirectInterface::LAST_HIT_AT] = $resource->lastHitAtExpression();

        return $this;
    }

    /**
     * The count query, without the hit totals unless a filter needs them.
     *
     * Core's count select is the collection's select with its columns swapped for COUNT(*), so it
     * keeps the join on an aggregate of the whole hit table, which adds nothing to a count (one row
     * per rule either way) and costs a pass over that table on every grid page. resetJoinLeft()
     * drops a LEFT JOIN nothing in the query refers to: a filter on `hits` or `last_hit_at` does
     * (their mapped expressions name the join), so the join stays exactly then.
     *
     * @return \Magento\Framework\DB\Select
     */
    public function getSelectCountSql()
    {
        $countSelect = parent::getSelectCountSql();
        $countSelect->resetJoinLeft();

        return $countSelect;
    }

    /**
     * Keep the rules that apply to any of these store views (0 = the rules for all store views).
     *
     * @param int[] $storeIds
     * @return $this
     */
    public function addStoreFilter(array $storeIds): self
    {
        $this->addFieldToFilter(self::STORE_FILTER_FIELD, ['in' => $storeIds]);

        return $this;
    }

    /**
     * Translate a `store_id` filter into a condition on the rule's store links.
     *
     * A subquery rather than a join, so a rule linked to several of the store views asked for is
     * listed once, without a GROUP BY that would change how the page is counted. Done here rather
     * than in addFieldToFilter(), so `store_id` works inside an OR of filters as well.
     *
     * @param string|array $field
     * @param null|string|array $condition
     * @phpstan-param string|mixed[] $field
     * @phpstan-param null|string|mixed[] $condition
     * @throws InputException A store filter with a condition other than eq, in, neq or nin, or a value
     *                        that is not a store view ID
     * @return string
     */
    protected function _translateCondition($field, $condition)
    {
        if ($field !== self::STORE_FILTER_FIELD) {
            return parent::_translateCondition($field, $condition);
        }

        [$linked, $storeIds] = $this->storeCondition($condition);
        if ($storeIds === []) {
            // No store views asked for: nothing is linked to none, everything is unlinked from none.
            return $linked ? '1 = 0' : '1 = 1';
        }

        $links = $this->getConnection()->select()
            ->from(['store_link' => $this->getTable(RedirectResource::STORE_TABLE)], [RedirectInterface::REDIRECT_ID])
            ->where('store_link.store_id IN (?)', $storeIds);

        return \sprintf('main_table.redirect_id %s (%s)', $linked ? 'IN' : 'NOT IN', $links->assemble());
    }

    /**
     * Give every loaded rule its store views, in one query for the page.
     *
     * @return $this
     */
    protected function _afterLoad()
    {
        $redirectIds = array_map('intval', $this->getColumnValues(RedirectInterface::REDIRECT_ID));
        $storeIds    = $this->redirectResource()->lookupStoreIds($redirectIds);
        foreach ($this->_items as $item) {
            $item->setData(RedirectInterface::STORE_IDS, $storeIds[(int) $item->getId()] ?? []);
        }

        return parent::_afterLoad();
    }

    /**
     * Whether a store filter keeps linked or unlinked rules, and for which store views.
     *
     * @param mixed $condition A store view ID, or [condition => store view ID, IDs or comma list]
     * @throws InputException
     * @return mixed[]
     * @phpstan-return array{0: bool, 1: list<int>}
     */
    private function storeCondition(mixed $condition): array
    {
        if (!\is_array($condition)) {
            $condition = ['eq' => $condition];
        }
        $type = \count($condition) === 1 ? (string) array_key_first($condition) : '';
        if (!isset(self::STORE_CONDITIONS[$type])) {
            throw new InputException(__('The "store_id" filter supports the eq, in, neq and nin conditions only.'));
        }

        $value = $condition[$type];
        if (\is_string($value) && ($type === 'in' || $type === 'nin')) {
            // REST sends a list as one comma-separated string.
            $value = $value === '' ? [] : explode(',', $value);
        }
        $storeIds = [];
        foreach ((array) $value as $storeId) {
            // A store view code, or a typo, would otherwise match nothing and look like an empty
            // result rather than a mistake.
            if (!is_numeric($storeId)) {
                throw new InputException(__(
                    'The "store_id" filter takes store IDs; "%1" is not one.',
                    \is_scalar($storeId) ? (string) $storeId : get_debug_type($storeId)
                ));
            }
            $storeIds[] = (int) $storeId;
        }

        return [self::STORE_CONDITIONS[$type], array_values(array_unique($storeIds))];
    }

    /**
     * The collection's resource model, typed.
     *
     * @throws \LogicException
     * @return RedirectResource
     */
    private function redirectResource(): RedirectResource
    {
        $resource = $this->getResource();
        if (!$resource instanceof RedirectResource) {
            throw new \LogicException(\sprintf(
                '%s reads through %s; %s given.',
                self::class,
                RedirectResource::class,
                $resource::class
            ));
        }

        return $resource;
    }
}

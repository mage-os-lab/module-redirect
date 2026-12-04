<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Api\SearchCriteria\CollectionProcessor\FilterProcessor;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor\CustomFilterInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;

/**
 * The `store_id` filter of RedirectRepositoryInterface::getList(): rules by the store views they
 * apply to.
 *
 * A rule has no `store_id` column; its store views are links in `mageos_redirect_store`. This is the
 * named place a search criteria's `store_id` filter goes through, wired to the repository's
 * collection processor in etc/di.xml as core's CMS pages wire PageStoreFilter. The condition itself
 * is the collection's (Collection::_translateCondition()): `eq` and `in` keep the rules linked to
 * the given store views, `neq` and `nin` the rules linked to none of them, and store view IDs are
 * exact, so 0 finds the rules for all store views rather than every rule.
 *
 * As with core's CMS store filter, the condition is added on its own, so within a filter group it
 * is combined with the group's other filters by AND, not OR.
 */
class RedirectStoreFilter implements CustomFilterInterface
{
    /**
     * Filter the rules by store view.
     *
     * @param Filter $filter
     * @param AbstractDb $collection
     * @throws \InvalidArgumentException The processor was wired to another entity's collection
     * @return bool Always true: the filter is applied
     */
    public function apply(Filter $filter, AbstractDb $collection)
    {
        if (!$collection instanceof Collection) {
            throw new \InvalidArgumentException(\sprintf(
                '%s filters %s only; %s given. Check the collection processor it is wired into.',
                self::class,
                Collection::class,
                $collection::class
            ));
        }

        $conditionType = (string) ($filter->getConditionType() ?: 'eq');
        $collection->addFieldToFilter(Collection::STORE_FILTER_FIELD, [$conditionType => $filter->getValue()]);

        return true;
    }
}

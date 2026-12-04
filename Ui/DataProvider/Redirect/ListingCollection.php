<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\DataProvider\Redirect;

use Magento\Framework\Api\Search\AggregationInterface;
use Magento\Framework\Api\Search\SearchResultInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\Document;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;

/**
 * The redirect grid's data source (`mageos_redirect_listing_data_source`).
 *
 * It is the module's own Collection, as core's CMS page grid collection extends the CMS one, so the
 * grid sees what the repository sees: every row has its `store_ids`, `hits` and `last_hit_at`, and
 * the store, hits and last-hit filters and sorting work. A generic UI-component search result over
 * the rule table would have none of them.
 *
 * Differences from the repository's collection:
 * - rows are UI-component Documents, which is what the grid's data provider reads;
 * - it also answers to the SearchResultInterface the data provider asks for;
 * - an `expired` field, for the Expired filter: a rule that is off and whose expiry has passed.
 *   That is what the expiry job leaves behind, and the filter's job is to find those again. It is
 *   computed against the database clock in UTC, the zone `expires_at` is stored in.
 */
class ListingCollection extends Collection implements SearchResultInterface
{
    /**
     * The filterable, sortable field for "off and past its expiry".
     */
    public const EXPIRED_FIELD = 'expired';

    /**
     * @var AggregationInterface|null
     */
    protected $aggregations;

    /**
     * Read Documents instead of models.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init(Document::class, RedirectResource::class);
    }

    /**
     * Add the `expired` expression, as a column and as a field filters and sorting can use.
     *
     * @return $this
     */
    protected function _initSelect()
    {
        parent::_initSelect();
        $expired = new \Zend_Db_Expr(\sprintf(
            'IF(main_table.%1$s = 0 AND main_table.%2$s IS NOT NULL AND main_table.%2$s < UTC_TIMESTAMP(), 1, 0)',
            RedirectInterface::IS_ACTIVE,
            RedirectInterface::EXPIRES_AT
        ));
        $this->getSelect()->columns([self::EXPIRED_FIELD => $expired]);
        $this->_map['fields'][self::EXPIRED_FIELD] = $expired;

        return $this;
    }

    /**
     * Get the aggregations.
     *
     * @return AggregationInterface|null
     */
    public function getAggregations()
    {
        return $this->aggregations;
    }

    /**
     * Set the aggregations.
     *
     * @param AggregationInterface $aggregations
     * @return $this
     */
    public function setAggregations($aggregations)
    {
        $this->aggregations = $aggregations;

        return $this;
    }

    /**
     * Not used: the data provider applies its filters to this collection directly.
     *
     * @return SearchCriteriaInterface|null
     */
    public function getSearchCriteria()
    {
        return null;
    }

    /**
     * Not used; see getSearchCriteria().
     *
     * @param SearchCriteriaInterface|null $searchCriteria
     * @return $this
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function setSearchCriteria(?SearchCriteriaInterface $searchCriteria = null)
    {
        return $this;
    }

    /**
     * The number of rows the filters match, for the grid's pager.
     *
     * @return int
     */
    public function getTotalCount()
    {
        return $this->getSize();
    }

    /**
     * Not used: the count is always the collection's own.
     *
     * @param int $totalCount
     * @return $this
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function setTotalCount($totalCount)
    {
        return $this;
    }

    /**
     * Not used: the items are always the collection's own.
     *
     * @param \Magento\Framework\Api\ExtensibleDataInterface[]|null $items
     * @return $this
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function setItems(?array $items = null)
    {
        return $this;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectSearchResultsInterface;

/**
 * Reads and writes redirect rules; the REST API at /V1/mageos-redirect/redirects is this
 * interface.
 *
 * Every write goes through the same validation, whichever way it arrives (admin, REST, import).
 * A rule is unique per request path, store view and source: a second rule for the same three is
 * refused, naming the rule already there.
 *
 * The by-path methods let an integration that knows paths but not IDs keep rules in step:
 * saveByPath() creates or updates, deleteByPath() removes one store view.
 *
 * @api
 */
interface RedirectRepositoryInterface
{
    /**
     * Create a rule, or update the one with the same ID.
     *
     * @param \MageOS\Redirect\Api\Data\RedirectInterface $redirect
     * @throws \Magento\Framework\Exception\InputException A field is invalid; the message names it
     * @throws \Magento\Framework\Exception\NoSuchEntityException The ID is set but no rule has it
     * @throws \Magento\Framework\Exception\CouldNotSaveException
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function save(RedirectInterface $redirect): RedirectInterface;

    /**
     * Get a rule by ID.
     *
     * @param int $redirectId
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function getById(int $redirectId): RedirectInterface;

    /**
     * Find rules. `store_id` filters on the store views a rule applies to.
     *
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \MageOS\Redirect\Api\Data\RedirectSearchResultsInterface
     */
    public function getList(SearchCriteriaInterface $searchCriteria): RedirectSearchResultsInterface;

    /**
     * Delete a rule.
     *
     * @param \MageOS\Redirect\Api\Data\RedirectInterface $redirect
     * @throws \Magento\Framework\Exception\CouldNotDeleteException
     * @return bool
     */
    public function delete(RedirectInterface $redirect): bool;

    /**
     * Delete a rule by ID.
     *
     * @param int $redirectId
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     * @throws \Magento\Framework\Exception\CouldNotDeleteException
     * @return bool
     */
    public function deleteById(int $redirectId): bool;

    /**
     * Create or update the rule for a request path, without knowing its ID.
     *
     * Looks up rules with the same request path and source that apply to any of the given store
     * views: none → a new rule; one → that rule is updated, its store views replaced by the given
     * ones; more than one → refused, naming them. The ID on the given rule is ignored.
     *
     * @param \MageOS\Redirect\Api\Data\RedirectInterface $redirect
     * @throws \Magento\Framework\Exception\InputException A field is invalid, or the path matches
     *                                                     more than one rule; the message says which
     * @throws \Magento\Framework\Exception\CouldNotSaveException
     * @return \MageOS\Redirect\Api\Data\RedirectInterface
     */
    public function saveByPath(RedirectInterface $redirect): RedirectInterface;

    /**
     * Remove a store view from the rule for a request path.
     *
     * The rule is deleted with its last store view.
     *
     * @param string $requestPath
     * @param int $storeId The store view to remove (0 = the rule for all store views)
     * @param string $source RedirectInterface::SOURCE_MANUAL or SOURCE_AUTO
     * @throws \Magento\Framework\Exception\NoSuchEntityException No rule has that path and source in
     *                                                            that store view
     * @throws \Magento\Framework\Exception\CouldNotDeleteException
     * @return bool
     */
    public function deleteByPath(
        string $requestPath,
        int $storeId,
        string $source = RedirectInterface::SOURCE_MANUAL
    ): bool;
}

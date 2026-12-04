<?php

declare(strict_types=1);

namespace MageOS\Redirect\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * A page of redirect rules found by RedirectRepositoryInterface::getList().
 *
 * @api
 */
interface RedirectSearchResultsInterface extends SearchResultsInterface
{
    /**
     * Get the rules.
     *
     * @return \MageOS\Redirect\Api\Data\RedirectInterface[]
     */
    public function getItems();

    /**
     * Set the rules.
     *
     * @param \MageOS\Redirect\Api\Data\RedirectInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}

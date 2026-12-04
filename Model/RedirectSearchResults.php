<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\Api\SearchResults;
use MageOS\Redirect\Api\Data\RedirectSearchResultsInterface;

/**
 * A page of redirect rules from RedirectRepositoryInterface::getList().
 *
 * Core's SearchResults does the work; this class exists so the object is a
 * RedirectSearchResultsInterface, whose item type REST reads to serialise each rule, as core's CMS
 * search results do.
 */
class RedirectSearchResults extends SearchResults implements RedirectSearchResultsInterface
{
}

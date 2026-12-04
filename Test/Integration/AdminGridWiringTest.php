<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration;

use Magento\Cms\Model\ResourceModel\Block\Grid\Collection as CmsBlockGridCollection;
use Magento\Cms\Model\ResourceModel\Page\Grid\Collection as CmsPageGridCollection;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Ui\DataProvider\Redirect\ListingCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The redirect grid's data source is registered beside every other admin grid's, not instead of them.
 *
 * Every admin UI grid finds its collection through CollectionFactory::getReport() and the
 * `collections` argument, which core and other modules declare in the global di.xml. An area's
 * argument replaces the global one whole, so when this module declared its item in
 * etc/adminhtml/di.xml, the admin's list held only the redirect grid. Every other grid then failed
 * with "Not registered handle": CMS pages and blocks, customers, orders, MageOS_Faq's grid (PLAN-I
 * Phase 5, found by MageOS_Faq's suite). Core's CMS grids stand for all of them.
 *
 * @magentoAppArea adminhtml
 */
class AdminGridWiringTest extends TestCase
{
    /**
     * @dataProvider dataSources
     * @param string $dataSource
     * @param class-string $collection
     * @return void
     */
    #[DataProvider('dataSources')]
    public function testEachAdminGridFindsItsCollection(string $dataSource, string $collection): void
    {
        $factory = Bootstrap::getObjectManager()->create(CollectionFactory::class);

        $this->assertInstanceOf($collection, $factory->getReport($dataSource));
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function dataSources(): array
    {
        return [
            'the redirect grid'      => ['mageos_redirect_listing_data_source', ListingCollection::class],
            'core\'s CMS page grid'  => ['cms_page_listing_data_source', CmsPageGridCollection::class],
            'core\'s CMS block grid' => ['cms_block_listing_data_source', CmsBlockGridCollection::class],
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Api;

use Magento\Framework\Api\SearchCriteria\CollectionProcessor;
use Magento\Framework\Api\SearchCriteria\CollectionProcessor\FilterProcessor;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Api\SearchCriteria\CollectionProcessor\FilterProcessor\RedirectStoreFilter;
use PHPUnit\Framework\TestCase;

/**
 * getList()'s `store_id` filter goes through RedirectStoreFilter, wired in etc/di.xml as core's CMS
 * pages wire theirs (PLAN-I §6.7): the repository's collection processor filters with a filter
 * processor that has it as its `store_id` custom filter.
 *
 * None of these classes has a getter for its collaborators, so the wiring is read from their
 * private properties, walking up to the class that declares each.
 */
class StoreFilterWiringTest extends TestCase
{
    public function testTheRepositoryFiltersStoreIdThroughTheStoreFilter(): void
    {
        $repository = Bootstrap::getObjectManager()->create(RedirectRepositoryInterface::class);

        $collectionProcessor = $this->property($repository, 'collectionProcessor');
        $this->assertInstanceOf(CollectionProcessor::class, $collectionProcessor);

        $processors = (array) $this->property($collectionProcessor, 'processors');
        $this->assertArrayHasKey('filters', $processors);
        $this->assertArrayHasKey('sorting', $processors);
        $this->assertArrayHasKey('pagination', $processors);
        $this->assertInstanceOf(FilterProcessor::class, $processors['filters']);

        $customFilters = (array) $this->property($processors['filters'], 'customFilters');
        $this->assertArrayHasKey('store_id', $customFilters);
        $this->assertInstanceOf(RedirectStoreFilter::class, $customFilters['store_id']);
    }

    /**
     * Read a private property of an object, declared on its class or a parent.
     *
     * @param object $object
     * @param string $name
     * @return mixed
     */
    private function property(object $object, string $name): mixed
    {
        $reflection = new \ReflectionClass($object);
        while (!$reflection->hasProperty($name) && $reflection->getParentClass() !== false) {
            $reflection = $reflection->getParentClass();
        }
        $this->assertTrue($reflection->hasProperty($name), $object::class . ' has no property ' . $name);

        return $reflection->getProperty($name)->getValue($object);
    }
}

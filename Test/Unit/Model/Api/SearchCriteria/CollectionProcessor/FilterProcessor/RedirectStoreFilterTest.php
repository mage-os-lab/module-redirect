<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Api\SearchCriteria\CollectionProcessor\FilterProcessor;

use Magento\Framework\Api\Filter;
use Magento\Framework\Data\Collection\AbstractDb;
use MageOS\Redirect\Model\Api\SearchCriteria\CollectionProcessor\FilterProcessor\RedirectStoreFilter;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A search criteria's `store_id` filter reaches the rule collection's store condition with its
 * condition type intact; what each condition means is the collection's, tested against a database
 * in Test/Integration/Model/ResourceModel/Redirect/CollectionTest.
 */
class RedirectStoreFilterTest extends TestCase
{
    /**
     * @dataProvider conditions
     * @param string|null $conditionType
     * @param string $expectedType
     */
    #[DataProvider('conditions')]
    public function testTheFilterIsHandedToTheCollectionsStoreCondition(
        ?string $conditionType,
        string $expectedType
    ): void {
        $filter = new Filter();
        $filter->setField('store_id');
        $filter->setValue('0,1');
        if ($conditionType !== null) {
            $filter->setConditionType($conditionType);
        }
        $collection = $this->createMock(Collection::class);
        $collection->expects($this->once())
            ->method('addFieldToFilter')
            ->with(Collection::STORE_FILTER_FIELD, [$expectedType => '0,1']);

        $this->assertTrue((new RedirectStoreFilter())->apply($filter, $collection));
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function conditions(): array
    {
        return [
            'no condition is eq, as for any filter' => [null, 'eq'],
            'eq'                                   => ['eq', 'eq'],
            'in'                                   => ['in', 'in'],
            'nin'                                  => ['nin', 'nin'],
        ];
    }

    public function testWiredToAnotherEntitysCollectionItFailsSayingSo(): void
    {
        $filter = new Filter();
        $filter->setField('store_id');
        $filter->setValue('1');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Check the collection processor it is wired into.');

        (new RedirectStoreFilter())->apply($filter, $this->createStub(AbstractDb::class));
    }
}

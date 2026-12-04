<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\ResourceModel\Redirect;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The grid and the REST list count rules with the collection's count select. Core builds it from the
 * collection's own select, which carries the join on an aggregate of the whole hit table; it only
 * has to stay when a filter on `hits` or `last_hit_at` reads it.
 */
class CollectionTest extends TestCase
{
    /**
     * @dataProvider filters
     * @param string[] $conditions WHERE conditions
     * @param bool $joined Whether the count select still joins the hit totals
     */
    #[DataProvider('filters')]
    public function testTheCountSelectKeepsTheHitTotalsOnlyWhenAFilterReadsThem(array $conditions, bool $joined): void
    {
        $select = $this->ruleSelect();
        foreach ($conditions as $condition) {
            $select->where($condition);
        }

        $count = $this->collection($select)->getSelectCountSql();

        $this->assertSame($joined ? ['main_table', RedirectResource::HIT_TOTALS_ALIAS] : ['main_table'], array_keys(
            $count->getPart(Select::FROM)
        ));
        $this->assertSame('COUNT(*)', (string) $count->getPart(Select::COLUMNS)[0][1]);
        $this->assertSame([], $count->getPart(Select::ORDER));
    }

    /**
     * @return array<string, array{0: string[], 1: bool}>
     */
    public static function filters(): array
    {
        return [
            'no filter'                          => [[], false],
            'a filter on a rule field'           => [['main_table.is_active = 1'], false],
            'a store filter (a subquery)'        => [['main_table.redirect_id IN (SELECT redirect_id FROM s)'], false],
            'hits'                               => [['IFNULL(hit_totals.hits, 0) = 0'], true],
            'last hit'                           => [['hit_totals.last_hit_at < \'2026-01-01\''], true],
            'hits beside a rule field'           => [
                ['main_table.is_active = 1', 'IFNULL(hit_totals.hits, 0) > 5'],
                true,
            ],
        ];
    }

    public function testTheListingSelectItselfIsUntouched(): void
    {
        $select = $this->ruleSelect();

        $this->collection($select)->getSelectCountSql();

        $this->assertSame(
            ['main_table', RedirectResource::HIT_TOTALS_ALIAS],
            array_keys($select->getPart(Select::FROM)),
            'The count works on a copy: the rows listed still carry hits and last_hit_at.'
        );
    }

    /**
     * A select as the collection builds it: the rules, left-joined to the hit totals, ordered and paged.
     *
     * @return Select
     */
    private function ruleSelect(): Select
    {
        $adapter = $this->createStub(Mysql::class);
        $adapter->method('getQuoteIdentifierSymbol')->willReturn('`');
        // where() passes every condition through quoteInto(); the conditions here have no `?`.
        $adapter->method('quoteInto')->willReturnCallback(static fn (string $text): string => $text);
        $select = new Select($adapter, $this->createStub(SelectRenderer::class));

        $select->from(['main_table' => 'mageos_redirect'])
            ->joinLeft(
                [RedirectResource::HIT_TOTALS_ALIAS => 'mageos_redirect_hit'],
                RedirectResource::HIT_TOTALS_ALIAS . '.redirect_id = main_table.redirect_id',
                ['hits' => new \Zend_Db_Expr('IFNULL(hit_totals.hits, 0)'), 'last_hit_at']
            )
            ->order('main_table.redirect_id DESC')
            ->limitPage(2, 20);

        return $select;
    }

    /**
     * The real collection class over the given select, with nothing else of it built.
     *
     * @param Select $select
     * @return Collection
     */
    private function collection(Select $select): Collection
    {
        $collection = (new \ReflectionClass(Collection::class))->newInstanceWithoutConstructor();
        $property   = new \ReflectionProperty(Collection::class, '_select');
        $property->setValue($collection, $select);

        return $collection;
    }
}

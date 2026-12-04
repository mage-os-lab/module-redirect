<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\ResourceModel\Redirect;

use Magento\Framework\Exception\InputException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the admin grid, the exporter and getList() read: the `store_id` filter on a rule's store
 * links, the hit totals as filterable and sortable fields, and the store views on every item.
 *
 * Each test filters to its own rules (request paths starting `coll-`), so rules other suites leave
 * behind can't change the answer.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class CollectionTest extends TestCase
{
    /**
     * The test's rules by name: all (store view 0), view (the default store view), both.
     *
     * @var array<string, int>|null
     */
    private ?array $ids = [];

    /**
     * The default store view's ID.
     *
     * @var int|null
     */
    private ?int $storeId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $objectManager = Bootstrap::getObjectManager();
        $this->storeId = (int) $objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();
        $repository    = $objectManager->get(RedirectRepositoryInterface::class);

        $this->ids = [];
        foreach (['all' => [0], 'view' => [$this->storeId], 'both' => [0, $this->storeId]] as $name => $storeIds) {
            $rule = $objectManager->create(RedirectInterface::class);
            $rule->setRequestPath('coll-' . $name);
            $rule->setTargetPath('target.html');
            $rule->setStoreIds($storeIds);
            $this->ids[$name] = (int) $repository->save($rule)->getRedirectId();
        }
    }

    /**
     * @dataProvider storeConditions
     * @param string $condition
     * @param string $storeViews "all", "view" or "all,view": 0, the default store view, or both
     * @param string[] $expected The rules found, by name
     */
    #[DataProvider('storeConditions')]
    public function testTheStoreFilterKeepsRulesByTheirExactStoreViews(
        string $condition,
        string $storeViews,
        array $expected
    ): void {
        $value = str_replace(['all', 'view'], ['0', (string) $this->storeId], $storeViews);

        $found = $this->ruleNames($this->collection()->addFieldToFilter('store_id', [$condition => $value]));

        $this->assertSame($expected, $found);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function storeConditions(): array
    {
        return [
            'eq 0 is the rules for all store views, not every rule' => ['eq', 'all', ['all', 'both']],
            'eq a store view'                                       => ['eq', 'view', ['view', 'both']],
            'in a comma list'                                       => ['in', 'all,view', ['all', 'view', 'both']],
            'neq a store view'                                      => ['neq', 'view', ['all']],
            'nin both'                                              => ['nin', 'all,view', []],
        ];
    }

    public function testAStoreViewIdOnItsOwnIsAnEqFilter(): void
    {
        $this->assertSame(['all', 'both'], $this->ruleNames($this->collection()->addFieldToFilter('store_id', 0)));
    }

    /**
     * Linked to two of the store views asked for, a rule is still one row, and counted once.
     */
    public function testARuleLinkedToSeveralRequestedStoreViewsIsListedAndCountedOnce(): void
    {
        $collection = $this->collection()->addStoreFilter([0, (int) $this->storeId]);

        $this->assertSame(['all', 'view', 'both'], $this->ruleNames($collection));
        $this->assertSame(3, $collection->getSize());
    }

    public function testTheStoreFilterWorksInsideAnOrOfFilters(): void
    {
        $collection = $this->collection()->addFieldToFilter(
            ['store_id', 'request_path'],
            [['eq' => (string) $this->storeId], ['eq' => 'coll-all']]
        );

        $this->assertSame(['all', 'view', 'both'], $this->ruleNames($collection));
    }

    public function testAStoreFilterWithAnotherConditionIsRefused(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('eq, in, neq and nin');

        $this->collection()->addFieldToFilter('store_id', ['like' => '1%']);
    }

    /**
     * A store view code instead of an ID would otherwise find nothing and look like an empty result.
     */
    public function testAStoreFilterValueThatIsNotAnIdIsRefused(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('"default" is not one');

        $this->collection()->addFieldToFilter('store_id', ['eq' => 'default']);
    }

    public function testEveryItemCarriesItsStoreViews(): void
    {
        $storeIds = [];
        foreach ($this->collection() as $rule) {
            $this->assertInstanceOf(RedirectInterface::class, $rule);
            $storeIds[$rule->getRequestPath()] = $rule->getStoreIds();
        }

        $this->assertSame(
            ['coll-all' => [0], 'coll-view' => [$this->storeId], 'coll-both' => [0, $this->storeId]],
            $storeIds
        );
    }

    /**
     * Finding the rules nobody reaches: `hits` eq 0, and sorting by hits.
     */
    public function testHitTotalsCanBeFilteredAndSortedOn(): void
    {
        $this->recordHits($this->ids['view'] ?? 0, 4, '2026-11-01 10:00:00');
        $this->recordHits($this->ids['both'] ?? 0, 9, '2026-11-02 10:00:00');

        $this->assertSame(['all'], $this->ruleNames($this->collection()->addFieldToFilter('hits', 0)));
        $this->assertSame(
            ['view', 'both'],
            $this->ruleNames($this->collection()->addFieldToFilter('hits', ['gt' => 0]))
        );
        $this->assertSame(
            ['both'],
            $this->ruleNames($this->collection()->addFieldToFilter('last_hit_at', ['gteq' => '2026-11-02 00:00:00']))
        );
        $this->assertSame(1, $this->collection()->addFieldToFilter('hits', 0)->getSize());

        $sorted = $this->collection(false)->setOrder('hits', Collection::SORT_ORDER_DESC);
        $this->assertSame(['both', 'view', 'all'], $this->ruleNames($sorted));
    }

    /**
     * The test's rules, in ID order unless asked otherwise.
     *
     * @param bool $byId
     * @return Collection
     */
    private function collection(bool $byId = true): Collection
    {
        $collection = Bootstrap::getObjectManager()->get(CollectionFactory::class)->create();
        $collection->addFieldToFilter('request_path', ['like' => 'coll-%']);
        if ($byId) {
            $collection->setOrder('redirect_id', Collection::SORT_ORDER_ASC);
        }

        return $collection;
    }

    /**
     * The names of the rules a collection holds, in its order.
     *
     * @param Collection $collection
     * @return string[]
     */
    private function ruleNames(Collection $collection): array
    {
        $names = [];
        foreach ($collection as $rule) {
            $this->assertInstanceOf(RedirectInterface::class, $rule);
            $names[] = substr($rule->getRequestPath(), \strlen('coll-'));
        }

        return $names;
    }

    /**
     * Write a hit row in the default store view, through the resource model's connection.
     *
     * @param int $redirectId
     * @param int $hits
     * @param string $lastHitAt UTC
     * @return void
     */
    private function recordHits(int $redirectId, int $hits, string $lastHitAt): void
    {
        $resource = Bootstrap::getObjectManager()->get(RedirectResource::class);
        $resource->getConnection()->insert($resource->getTable(RedirectResource::HIT_TABLE), [
            'redirect_id' => $redirectId,
            'store_id'    => $this->storeId,
            'hits'        => $hits,
            'last_hit_at' => $lastHitAt,
        ]);
    }
}

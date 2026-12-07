<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Export;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection as DataCollection;
use Magento\Framework\DB\Helper as DbHelper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Notification\NotifierInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Export\Adapter\AbstractAdapter;
use Magento\ImportExport\Model\Export\Adapter\Factory as ExportAdapterFactory;
use Magento\ImportExport\Model\Export\ConfigInterface as ExportConfigInterface;
use Magento\ImportExport\Model\Export\Entity\Factory as ExportEntityFactory;
use Magento\ImportExport\Model\Export\Factory as ExportFactory;
use Magento\ImportExport\Model\Export\FileInfo;
use Magento\ImportExport\Model\LocaleEmulatorInterface;
use Magento\ImportExport\Model\ResourceModel\CollectionByPagesIteratorFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Export\FilterAttributes;
use MageOS\Redirect\Model\Export\Redirect;
use MageOS\Redirect\Model\Export\RuleCollection;
use MageOS\Redirect\Model\Import\CategoryPaths;
use MageOS\Redirect\Model\Import\FormulaGuard;
use MageOS\Redirect\Model\Import\StoreViewCodes;
use MageOS\Redirect\Model\Import\TargetReference;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use MageOS\Redirect\Test\Unit\Model\Import\BuildsRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What the export writes: the nine columns in the import's order, the cell conversions, spreadsheet-safe
 * text, paging through the rules, and each filter of core's form turned into a condition.
 *
 * Core's export base class takes a generated factory in its constructor, so this test needs an
 * installation: the mutation-testing run excludes the group.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class RedirectTest extends TestCase
{
    use BuildsRules;

    /**
     * Rows written, as column => cell.
     *
     * @var array<int, array<string, string>>
     */
    private array $written = [];

    /**
     * Conditions added to the collection: [field, condition].
     *
     * @var array<int, array{0: mixed, 1: mixed}>
     */
    private array $conditions = [];

    /**
     * Store view filters added to the collection.
     *
     * @var array<int, int[]>
     */
    private array $storeFilters = [];

    /**
     * Pages requested, in order.
     *
     * @var int[]
     */
    private array $pages = [];

    /**
     * The category target form each page was written in: true for name paths.
     *
     * @var bool[]
     */
    private array $namePathsAsked = [];

    /**
     * The category paths the entity is built with; a stub when a test doesn't set one.
     *
     * @var CategoryPaths|null
     */
    private ?CategoryPaths $categoryPaths = null;

    /**
     * The notifier the entity is built with; a stub when a test doesn't set one.
     *
     * @var NotifierInterface|null
     */
    private ?NotifierInterface $notifier = null;

    /**
     * What the doubled target reference calls ambiguous: rule ID => category ID.
     *
     * @var array<int, int>
     */
    private array $ambiguous = [];

    protected function setUp(): void
    {
        $this->written      = [];
        $this->conditions   = [];
        $this->storeFilters = [];
        $this->pages        = [];
        $this->namePathsAsked = [];
        $this->categoryPaths  = null;
        $this->notifier       = null;
        $this->ambiguous      = [];
    }

    public function testEveryRuleBecomesARowOfTheTenColumnsInTheImportsOrder(): void
    {
        $header = [];
        $csv    = $this->export([$this->rule(5, [
            'request_path'   => 'old/*',
            'target_type'    => 'url',
            'target_path'    => 'new/$1',
            'redirect_type'  => 302,
            'store_ids'      => [0],
            'not_found_only' => true,
            'is_active'      => false,
            'expires_at'     => '2030-01-01 00:00:00',
            'comment'        => 'a note',
            'source'         => 'auto',
            'sort_order'     => 10,
        ])], [], $header);

        $this->assertSame("the csv\n", $csv);
        $this->assertSame(
            [
                'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active',
                'expires_at', 'comment', 'source', 'sort_order',
            ],
            $header
        );
        $this->assertSame([[
            'request_path'    => 'old/*',
            'target'          => 'new/$1',
            'redirect_type'   => '302',
            'store_view_code' => 'all',
            'not_found_only'  => '1',
            'is_active'       => '0',
            'expires_at'      => '2030-01-01 00:00:00',
            'comment'         => 'a note',
            'source'          => 'auto',
            'sort_order'      => '10',
        ]], $this->written);
    }

    public function testEmptyFieldsAreEmptyCellsAndStoreViewsAreCodes(): void
    {
        $this->export([$this->rule(5, ['request_path' => 'gone', 'redirect_type' => 410, 'store_ids' => [2, 1]])]);

        $this->assertSame('', $this->written[0]['target']);
        $this->assertSame('', $this->written[0]['expires_at']);
        $this->assertSame('', $this->written[0]['comment']);
        $this->assertSame('default,german', $this->written[0]['store_view_code']);
    }

    public function testOnlyWhatCoreLeavesAloneIsNeutralisedHere(): void
    {
        $this->export([$this->rule(5, ['request_path' => 'a', 'comment' => '@sum', 'target_path' => '=1+1'])]);

        $this->assertSame(' @sum', $this->written[0]['comment'], 'At sign: ours.');
        $this->assertSame('=1+1', $this->written[0]['target'], 'Equals: core\'s writer adds the space, not us.');
    }

    public function testPagesAreReadUntilOneComesBackShort(): void
    {
        $page = array_map(
            fn (int $id): RedirectInterface => $this->rule($id, ['request_path' => 'p' . $id]),
            range(1, 1000)
        );

        $this->export($page, [$this->rule(1001, ['request_path' => 'last'])]);

        $this->assertSame([1, 2], $this->pages);
        $this->assertCount(1001, $this->written);
    }

    /**
     * @dataProvider categoryChoices
     * @param array<string, string> $filters
     * @param bool $namePaths
     */
    #[DataProvider('categoryChoices')]
    public function testCategoryTargetsAreNamePathsUnlessIdIsChosen(array $filters, bool $namePaths): void
    {
        $this->export([$this->rule(1, ['request_path' => 'a'])], [], $header, $filters);

        $this->assertSame([$namePaths], $this->namePathsAsked);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: bool}>
     */
    public static function categoryChoices(): array
    {
        return [
            'nothing chosen'  => [[], true],
            'left unselected' => [['category_targets' => ''], true],
            'name path'       => [['category_targets' => 'path'], true],
            'id'              => [['category_targets' => 'id'], false],
        ];
    }

    public function testEachExportStartsFromAFreshReadOfTheCategoryTreeAndDropsItAtTheEnd(): void
    {
        $this->categoryPaths = $this->createMock(CategoryPaths::class);
        // One reset at the start and one at the end of each of the two exports.
        $this->categoryPaths->expects($this->exactly(4))->method('_resetState');

        // Two exports one after another, as a queue consumer runs them.
        $this->export([$this->rule(1, ['request_path' => 'a'])]);
        $this->export([$this->rule(1, ['request_path' => 'a'])]);
    }

    public function testAmbiguousCategoryPathsAreReportedOnceWithTheRuleCountAndTheDistinctIds(): void
    {
        $this->ambiguous = [1 => 9, 2 => 8, 3 => 9];
        $this->notifier  = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addMajor')->with(
            $this->callback(
                static fn ($title): bool => (string) $title === 'Some category targets were exported as IDs'
            ),
            $this->callback(
                static fn ($text): bool => (string) $text === '3 redirects point to a category whose name path is'
                    . ' shared with another category, so the export wrote their category as an ID (category IDs'
                    . ' 8, 9) instead of a name path. The file imports back correctly into this store. To export'
                    . ' them as name paths, give those categories unique names.'
            )
        );

        $this->export([$this->rule(1, ['request_path' => 'a'])]);
    }

    public function testTheListOfCategoryIdsIsCappedAtTwentyAndEndsWithAnEllipsis(): void
    {
        $this->ambiguous = array_combine(range(1, 25), range(101, 125));
        $this->notifier  = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addMajor')->with(
            $this->anything(),
            $this->callback(static fn ($text): bool => str_contains(
                (string) $text,
                '25 redirects point to a category'
            ) && str_contains(
                (string) $text,
                '(category IDs ' . implode(', ', range(101, 120)) . ', …)'
            ))
        );

        $this->export([$this->rule(1, ['request_path' => 'a'])]);
    }

    public function testTheAmbiguousPathsOfEveryPageAreReportedTogetherInOneNotification(): void
    {
        $this->ambiguous = [1 => 8];
        $this->notifier  = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->once())->method('addMajor');
        $page = array_map(
            fn (int $id): RedirectInterface => $this->rule($id, ['request_path' => 'p' . $id]),
            range(1, 1000)
        );

        $this->export($page, [$this->rule(1001, ['request_path' => 'last'])]);
    }

    public function testNothingIsReportedInIdModeEvenIfThePathsWouldBeAmbiguous(): void
    {
        $this->ambiguous = [1 => 8];
        $this->notifier  = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->never())->method('addMajor');

        $this->export([$this->rule(1, ['request_path' => 'a'])], [], $header, ['category_targets' => 'id']);
    }

    public function testNothingIsReportedWhenNoCategoryWasWrittenByIdForAnAmbiguousPath(): void
    {
        // A digits-only path, the tree root and category 0 are written as IDs too, silently: the
        // target reference does not list them, so there is nothing to report.
        $this->ambiguous = [];
        $this->notifier  = $this->createMock(NotifierInterface::class);
        $this->notifier->expects($this->never())->method('addMajor');

        $this->export([$this->rule(1, ['request_path' => 'a'])]);
    }

    public function testTheCategoryChoiceNarrowsNothing(): void
    {
        $this->export([$this->rule(1, ['request_path' => 'a'])], [], $header, ['category_targets' => 'id']);

        $this->assertSame([], $this->conditions);
        $this->assertSame([], $this->storeFilters);
    }

    public function testASingleShortPageIsOnePage(): void
    {
        $this->export([$this->rule(1, ['request_path' => 'a'])]);

        $this->assertSame([1], $this->pages);
    }

    public function testFiltersLeftEmptyAddNoCondition(): void
    {
        $this->export([], [], $header, [
            'request_path' => '',
            'is_active'    => '',
            'expires_at'   => ['', ''],
            'hits'         => ['', ''],
        ]);

        $this->assertSame([], $this->conditions);
        $this->assertSame([], $this->storeFilters);
    }

    public function testEachFilterBecomesItsCondition(): void
    {
        $this->export([], [], $header, [
            'request_path'    => 'old_page',
            'redirect_type'   => '301',
            'store_view_code' => '0',
            'not_found_only'  => '0',
            'is_active'       => '1',
            'source'          => 'auto',
            'expires_at'      => ['2030-01-31', '2030-02-28'],
            'hits'            => ['0', '10'],
        ]);

        $this->assertSame([
            ['request_path', ['like' => 'ESC:old_page']],
            ['redirect_type', ['eq' => '301']],
            ['not_found_only', ['eq' => '0']],
            ['is_active', ['eq' => '1']],
            ['source', ['eq' => 'auto']],
            ['expires_at', ['gteq' => '2030-01-31 00:00:00']],
            ['expires_at', ['lteq' => '2030-02-28 23:59:59']],
            ['hits', ['gteq' => 0]],
            ['hits', ['lteq' => 10]],
        ], $this->conditions);
        $this->assertSame([[0]], $this->storeFilters, 'The store view "0" is All Store Views, a real choice.');
    }

    public function testHalfARangeIsStillAFilter(): void
    {
        $this->export([], [], $header, ['hits' => ['5', '']]);

        $this->assertSame([['hits', ['gteq' => 5]]], $this->conditions);
    }

    public function testADateThatIsNotADateIsRefusedByName(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The date "next tuesday-ish" in the export filter is not a date.');

        $this->export([], [], $header, ['expires_at' => ['next tuesday-ish', '']]);
    }

    public function testItIsNotExportedItemByItem(): void
    {
        $this->expectException(\LogicException::class);

        $this->entity([], [], $header)->exportItem(new \stdClass());
    }

    public function testTheFilterFieldsComeFromTheFilterAttributes(): void
    {
        $attributes = $this->createStub(DataCollection::class);
        $filterAttributes = $this->createStub(FilterAttributes::class);
        $filterAttributes->method('get')->willReturn($attributes);

        $entity = $this->entity([], [], $header, $filterAttributes);

        $this->assertSame($attributes, $entity->getAttributeCollection());
        $this->assertSame('mageos_redirect', $entity->getEntityTypeCode());
    }

    /**
     * Run an export.
     *
     * @param RedirectInterface[] $firstPage
     * @param RedirectInterface[] $secondPage
     * @param string[]|null $header Receives the header columns
     * @param mixed[] $filters
     * @return string
     */
    private function export(
        array $firstPage,
        array $secondPage = [],
        ?array &$header = null,
        array $filters = []
    ): string {
        $entity = $this->entity($firstPage, $secondPage, $header);

        return (string) $this->exportModel($entity, $filters)->export();
    }

    /**
     * Core's Export model, set up as System > Export sets it up: the entity, the file format and the
     * form's filters are its data, and it hands that data to the entity adapter itself
     * (Export::_getEntityAdapter() calls setParameters(getData())).
     *
     * The export file helper is passed only where core's constructor takes one, from 2.4.9: there,
     * without it, core asks the ObjectManager, which a unit test does not have; before 2.4.9 the
     * class does not exist. Core only calls it for a queued export (a `file_name` in the data),
     * which no test here sets.
     *
     * @param Redirect $entity
     * @param mixed[] $filters
     * @return Export
     */
    private function exportModel(Redirect $entity, array $filters): Export
    {
        $exportConfig = $this->createStub(ExportConfigInterface::class);
        $exportConfig->method('getEntities')->willReturn(['mageos_redirect' => ['model' => Redirect::class]]);
        $exportConfig->method('getFileFormats')->willReturn(['csv' => ['model' => 'csv-adapter']]);
        $entityFactory = $this->createStub(ExportEntityFactory::class);
        $entityFactory->method('create')->willReturn($entity);
        $adapterFactory = $this->createStub(ExportAdapterFactory::class);
        $adapterFactory->method('create')->willReturn($this->writer);
        $localeEmulator = $this->createStub(LocaleEmulatorInterface::class);
        $localeEmulator->method('emulate')->willReturnCallback(static fn (callable $callback) => $callback());

        $arguments = [
            $this->createStub(LoggerInterface::class),
            $this->createStub(Filesystem::class),
            $exportConfig,
            $entityFactory,
            $adapterFactory,
            [
                'entity'                     => 'mageos_redirect',
                'file_format'                => 'csv',
                Export::FILTER_ELEMENT_GROUP => $filters,
            ],
            $localeEmulator,
        ];
        if ($this->exportTakesFileInfo()) {
            $arguments[] = $this->createStub(FileInfo::class);
        }

        return new Export(...$arguments);
    }

    /**
     * Whether core's Export constructor takes the export file helper, which arrived in 2.4.9.
     *
     * @return bool
     */
    private function exportTakesFileInfo(): bool
    {
        foreach ((new \ReflectionMethod(Export::class, '__construct'))->getParameters() as $parameter) {
            if (ltrim((string) $parameter->getType(), '?') === FileInfo::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The adapter the last entity() call prepared.
     *
     * @var AbstractAdapter|null
     */
    private ?AbstractAdapter $writer = null;

    /**
     * @param RedirectInterface[] $firstPage
     * @param RedirectInterface[] $secondPage
     * @param string[]|null $header
     * @param FilterAttributes|null $filterAttributes
     * @return Redirect
     */
    private function entity(
        array $firstPage,
        array $secondPage,
        ?array &$header,
        ?FilterAttributes $filterAttributes = null
    ): Redirect {
        $pages = [1 => $firstPage, 2 => $secondPage];

        $collection = $this->createStub(Collection::class);
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('setCurPage')->willReturnCallback(
            function (int $page) use ($collection): Collection {
                $this->pages[] = $page;

                return $collection;
            }
        );
        $collection->method('getItems')->willReturnCallback(
            fn (): array => $pages[end($this->pages)] ?? []
        );
        $collection->method('addFieldToFilter')->willReturnCallback(
            function ($field, $condition) use ($collection): Collection {
                $this->conditions[] = [$field, $condition];

                return $collection;
            }
        );
        $collection->method('addStoreFilter')->willReturnCallback(
            function (array $storeIds) use ($collection): Collection {
                $this->storeFilters[] = $storeIds;

                return $collection;
            }
        );
        $ruleCollection = $this->createStub(RuleCollection::class);
        $ruleCollection->method('create')->willReturn($collection);

        $writer = $this->createStub(AbstractAdapter::class);
        $writer->method('setHeaderCols')->willReturnCallback(
            function (array $columns) use ($writer, &$header): AbstractAdapter {
                $header = $columns;

                return $writer;
            }
        );
        $writer->method('writeRow')->willReturnCallback(
            function (array $row) use ($writer): AbstractAdapter {
                $this->written[] = $row;

                return $writer;
            }
        );
        // Core's CSV writer ends every line with a newline, and before 2.4.9 core's Export counts
        // newlines to decide whether anything was exported.
        $writer->method('getContents')->willReturn("the csv\n");

        $exportFactory = $this->createStub(ExportFactory::class);
        $exportFactory->method('create')->willReturn($this->createStub(DataCollection::class));
        $dbHelper = $this->createStub(DbHelper::class);
        $dbHelper->method('addLikeEscape')->willReturnCallback(fn (string $value): string => 'ESC:' . $value);

        $entity = new Redirect(
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(StoreManagerInterface::class),
            $exportFactory,
            $this->createStub(CollectionByPagesIteratorFactory::class),
            $ruleCollection,
            $filterAttributes ?? $this->createStub(FilterAttributes::class),
            $this->targetReference(),
            $this->storeViewCodes(),
            new FormulaGuard(),
            $dbHelper,
            $this->categoryPaths ?? $this->createStub(CategoryPaths::class),
            $this->notifier ?? $this->createStub(NotifierInterface::class)
        );
        $this->writer = $writer;

        return $entity;
    }

    /**
     * @return TargetReference
     */
    private function targetReference(): TargetReference
    {
        $reference = $this->createStub(TargetReference::class);
        $reference->method('ambiguousCategories')->willReturnCallback(fn (): array => $this->ambiguous);
        $reference->method('formatAll')->willReturnCallback(function (array $rules, bool $namePaths): array {
            $this->namePathsAsked[] = $namePaths;
            $cells = [];
            foreach ($rules as $rule) {
                $cells[(int) $rule->getRedirectId()] = (string) $rule->getTargetPath();
            }

            return $cells;
        });

        return $reference;
    }

    /**
     * @return StoreViewCodes
     */
    private function storeViewCodes(): StoreViewCodes
    {
        $default = $this->createStub(StoreInterface::class);
        $default->method('getId')->willReturn('1');
        $german = $this->createStub(StoreInterface::class);
        $german->method('getId')->willReturn('2');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(['default' => $default, 'german' => $german]);

        return new StoreViewCodes($storeManager);
    }

    /**
     * @param int $id
     * @param array<string, mixed> $fields
     * @return RedirectInterface
     */
    private function rule(int $id, array $fields): RedirectInterface
    {
        return $this->newRule($fields + [
            'redirect_id'   => $id,
            'target_type'   => 'url',
            'redirect_type' => 301,
            'store_ids'     => [1],
        ]);
    }
}

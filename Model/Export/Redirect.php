<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Export;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Helper as DbHelper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Notification\NotifierInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Export\AbstractEntity;
use Magento\ImportExport\Model\Export\Factory as ExportFactory;
use Magento\ImportExport\Model\ResourceModel\CollectionByPagesIteratorFactory;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Import\CategoryPaths;
use MageOS\Redirect\Model\Import\Columns;
use MageOS\Redirect\Model\Import\FormulaGuard;
use MageOS\Redirect\Model\Import\StoreViewCodes;
use MageOS\Redirect\Model\Import\TargetReference;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;

/**
 * The "Redirect Rules" export entity (System > Export, entity `mageos_redirect`).
 *
 * Writes the same ten columns the import reads (Import\Columns), so an export is an import file. Rules
 * are read through the module's own collection, a page at a time, in rule ID order.
 *
 * Filters are the ones FilterAttributes offers on core's form. The form's "Exclude" checkboxes are
 * ignored: a file with columns left out would not import. One field of that form, "Category targets
 * as", is no filter: it narrows no rule, and only chooses whether category targets are written as
 * name paths (the default) or IDs.
 *
 * Formula injection: the CSV writer core hands this class prefixes a space to a value starting with
 * `=`, `+` or `-` (Filesystem\Driver\File::filePutCsv()); FormulaGuard adds the same for `@`, tab and
 * carriage return, which core leaves, and for nothing else, so no cell is escaped twice.
 */
class Redirect extends AbstractEntity
{
    private const PAGE_SIZE = 1000;

    /**
     * How many category IDs the notification lists before it ends with "…".
     */
    private const NOTICE_CATEGORY_IDS = 20;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param ExportFactory $collectionFactory
     * @param CollectionByPagesIteratorFactory $resourceColFactory
     * @param RuleCollection $ruleCollection
     * @param FilterAttributes $filterAttributes
     * @param TargetReference $targetReference
     * @param StoreViewCodes $storeViewCodes
     * @param FormulaGuard $formulaGuard
     * @param DbHelper $dbHelper
     * @param CategoryPaths $categoryPaths Forgotten at the start of each export, so a path is never an old one
     * @param NotifierInterface $notifier Tells the admin when category targets had to be written as IDs
     * @param mixed[] $data
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        ExportFactory $collectionFactory,
        CollectionByPagesIteratorFactory $resourceColFactory,
        private readonly RuleCollection $ruleCollection,
        private readonly FilterAttributes $filterAttributes,
        private readonly TargetReference $targetReference,
        private readonly StoreViewCodes $storeViewCodes,
        private readonly FormulaGuard $formulaGuard,
        private readonly DbHelper $dbHelper,
        private readonly CategoryPaths $categoryPaths,
        private readonly NotifierInterface $notifier,
        array $data = []
    ) {
        parent::__construct($scopeConfig, $storeManager, $collectionFactory, $resourceColFactory, $data);
    }

    /**
     * @inheritdoc
     */
    public function getEntityTypeCode()
    {
        return Columns::ENTITY_CODE;
    }

    /**
     * The filter fields for core's export form.
     *
     * @return \Magento\Framework\Data\Collection
     */
    public function getAttributeCollection()
    {
        return $this->filterAttributes->get();
    }

    /**
     * Write every rule that passes the filters, a page at a time.
     *
     * @return string The CSV
     */
    public function export()
    {
        // Core runs exports in a long-lived queue consumer: a category renamed or moved since the last
        // job must not be written with its old path, so each export reads the category tree afresh.
        $this->categoryPaths->_resetState();
        try {
            return $this->writeRules();
        } finally {
            // A long-lived consumer must not keep the whole category tree in memory between jobs.
            $this->categoryPaths->_resetState();
        }
    }

    /**
     * Write the rules into the CSV (the body of export()).
     *
     * @return string The CSV
     */
    private function writeRules(): string
    {
        $writer = $this->getWriter();
        $writer->setHeaderCols($this->_getHeaderColumns());

        // Name paths unless "ID" was chosen; an empty choice (core's form can leave it unselected) is the default.
        $categoryNamePaths = $this->scalar($this->filters(), FilterAttributes::CATEGORY_TARGETS)
            !== FilterAttributes::CATEGORY_AS_ID;
        $page      = 1;
        $ambiguous = [];
        do {
            $collection = $this->_getEntityCollection();
            $collection->setPageSize(self::PAGE_SIZE)->setCurPage($page);
            /** @var RedirectInterface[] $rules */
            $rules   = array_values($collection->getItems());
            $targets = $this->targetReference->formatAll($rules, $categoryNamePaths);
            if ($categoryNamePaths) {
                $ambiguous += $this->targetReference->ambiguousCategories($rules);
            }
            foreach ($rules as $rule) {
                $writer->writeRow($this->cells($rule, $targets[(int) $rule->getRedirectId()] ?? ''));
                $this->_processedEntitiesCount++;
            }
            $this->_processedRowsCount += \count($rules);
            $page++;
        } while (\count($rules) === self::PAGE_SIZE);

        $contents = $writer->getContents();
        $this->warnOfAmbiguousCategories($ambiguous);

        return $contents;
    }

    /**
     * Tell the admin, once, that some category targets were written as IDs because their name path is shared.
     *
     * The same Major notification core's export raises when a file is ready, so it sits beside it. The
     * file always imports back, because such a category is written as an ID; the notice says why it isn't
     * a name path and what to change. Nothing is raised when no rule was written that way: in ID mode,
     * for a path that is only digits, or when every path was unique.
     *
     * @param int[] $ambiguous Rule ID => category ID of each rule written by ID for that reason
     * @phpstan-param array<int, int> $ambiguous
     * @return void
     */
    private function warnOfAmbiguousCategories(array $ambiguous): void
    {
        if ($ambiguous === []) {
            return;
        }
        $categoryIds = array_values(array_unique($ambiguous));
        sort($categoryIds);
        $listed = implode(', ', \array_slice($categoryIds, 0, self::NOTICE_CATEGORY_IDS));
        if (\count($categoryIds) > self::NOTICE_CATEGORY_IDS) {
            $listed .= ', …';
        }

        $this->notifier->addMajor(
            (string) __('Some category targets were exported as IDs'),
            (string) __(
                '%1 redirects point to a category whose name path is shared with another category, so the export'
                . ' wrote their category as an ID (category IDs %2) instead of a name path. The file imports back'
                . ' correctly into this store. To export them as name paths, give those categories unique names.',
                \count($ambiguous),
                $listed
            )
        );
    }

    /**
     * Not used: this entity is not exported item by item (core's legacy interface).
     *
     * @param mixed $item
     * @throws \LogicException
     */
    public function exportItem($item)
    {
        throw new \LogicException(Columns::ENTITY_CODE . ' is exported by export(), not item by item.');
    }

    /**
     * The ten columns, as the import reads them.
     *
     * @return string[]
     */
    protected function _getHeaderColumns()
    {
        return Columns::ALL;
    }

    /**
     * A fresh collection of the rules that pass the filters, in rule ID order.
     *
     * @throws LocalizedException A filter value that cannot be read
     * @return Collection
     */
    protected function _getEntityCollection()
    {
        $collection = $this->ruleCollection->create();
        $this->applyFilters($collection, $this->filters());
        $collection->setOrder(RedirectInterface::REDIRECT_ID, 'ASC');

        return $collection;
    }

    /**
     * One rule as a row of cells, each made safe for a spreadsheet.
     *
     * @param RedirectInterface $rule
     * @param string $target
     * @return string[]
     */
    private function cells(RedirectInterface $rule, string $target): array
    {
        $cells = [
            Columns::REQUEST_PATH    => $rule->getRequestPath(),
            Columns::TARGET          => $target,
            Columns::REDIRECT_TYPE   => (string) $rule->getRedirectType(),
            Columns::STORE_VIEW_CODE => $this->storeViewCodes->toCell($rule->getStoreIds()),
            Columns::NOT_FOUND_ONLY  => $rule->getNotFoundOnly() ? '1' : '0',
            Columns::IS_ACTIVE       => $rule->getIsActive() ? '1' : '0',
            Columns::EXPIRES_AT      => (string) $rule->getExpiresAt(),
            Columns::COMMENT         => (string) $rule->getComment(),
            Columns::SOURCE          => $rule->getSource(),
            Columns::SORT_ORDER      => (string) $rule->getSortOrder(),
        ];

        return array_map($this->formulaGuard->neutralise(...), $cells);
    }

    /**
     * The filter values from the export form.
     *
     * @return mixed[]
     */
    private function filters(): array
    {
        $filters = $this->_parameters[Export::FILTER_ELEMENT_GROUP] ?? [];

        return \is_array($filters) ? $filters : [];
    }

    /**
     * Narrow the collection to the filters that were filled in.
     *
     * @param Collection $collection
     * @param mixed[] $filters Filter code => value as the form posted it
     * @throws LocalizedException
     * @return void
     */
    private function applyFilters(Collection $collection, array $filters): void
    {
        $path = $this->scalar($filters, Columns::REQUEST_PATH);
        if ($path !== null) {
            $collection->addFieldToFilter(
                RedirectInterface::REQUEST_PATH,
                ['like' => $this->dbHelper->addLikeEscape($path, ['position' => 'any'])]
            );
        }
        foreach ([
            Columns::REDIRECT_TYPE  => RedirectInterface::REDIRECT_TYPE,
            Columns::NOT_FOUND_ONLY => RedirectInterface::NOT_FOUND_ONLY,
            Columns::IS_ACTIVE      => RedirectInterface::IS_ACTIVE,
            Columns::SOURCE         => RedirectInterface::SOURCE,
        ] as $filter => $field) {
            $value = $this->scalar($filters, $filter);
            if ($value !== null) {
                $collection->addFieldToFilter($field, ['eq' => $value]);
            }
        }
        $storeView = $this->scalar($filters, Columns::STORE_VIEW_CODE);
        if ($storeView !== null) {
            $collection->addStoreFilter([(int) $storeView]);
        }

        [$from, $to] = $this->range($filters, Columns::EXPIRES_AT);
        if ($from !== null) {
            $collection->addFieldToFilter(
                RedirectInterface::EXPIRES_AT,
                ['gteq' => $this->date($from)->format('Y-m-d 00:00:00')]
            );
        }
        if ($to !== null) {
            $collection->addFieldToFilter(
                RedirectInterface::EXPIRES_AT,
                ['lteq' => $this->date($to)->format('Y-m-d 23:59:59')]
            );
        }
        [$from, $to] = $this->range($filters, FilterAttributes::HITS);
        if ($from !== null) {
            $collection->addFieldToFilter(RedirectInterface::HITS, ['gteq' => (int) $from]);
        }
        if ($to !== null) {
            $collection->addFieldToFilter(RedirectInterface::HITS, ['lteq' => (int) $to]);
        }
    }

    /**
     * A filter's single value, or null when it was left empty.
     *
     * Compared as text, never as truthiness: "0" is a real choice (No, All Store Views).
     *
     * @param mixed[] $filters
     * @param string $code
     * @return string|null
     */
    private function scalar(array $filters, string $code): ?string
    {
        $value = $filters[$code] ?? null;
        if (!\is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }

    /**
     * A from/to filter's two ends; null for an end left empty.
     *
     * @param mixed[] $filters
     * @param string $code
     * @return array<int, string|null>
     */
    private function range(array $filters, string $code): array
    {
        $value = $filters[$code] ?? null;
        if (!\is_array($value) || \count($value) !== 2) {
            return [null, null];
        }
        [$from, $to] = array_values($value);

        return [
            \is_scalar($from) && trim((string) $from) !== '' ? trim((string) $from) : null,
            \is_scalar($to) && trim((string) $to) !== '' ? trim((string) $to) : null,
        ];
    }

    /**
     * A date typed into the form.
     *
     * @param string $value
     * @throws LocalizedException
     * @return \DateTimeImmutable
     */
    private function date(string $value): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new LocalizedException(__('The date "%1" in the export filter is not a date.', $value), $e);
        }
    }
}

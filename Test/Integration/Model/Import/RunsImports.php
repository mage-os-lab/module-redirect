<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Import;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;

/**
 * Drives Redirect Rules import and export the way System > Data Transfer does, through core's own
 * Import and Export models, and cleans up after itself.
 *
 * Everything a test creates carries the test's prefix in its request path, so the tidy-up removes
 * exactly those rules, through the repository (no SQL).
 */
trait RunsImports
{
    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * Files written under var/, relative to it.
     *
     * @var string[]|null
     */
    private ?array $files = [];

    /**
     * IDs of the CMS pages the test created.
     *
     * @var int[]|null
     */
    private ?array $pageIds = [];

    /**
     * @return void
     */
    private function startRunning(): void
    {
        $this->prefix  = 'b5-' . uniqid() . '/';
        $this->files   = [];
        $this->pageIds = [];
    }

    /**
     * Delete every rule under the prefix, the pages and the files.
     *
     * @return void
     */
    private function finishRunning(): void
    {
        foreach ($this->rulesUnder() as $rule) {
            $this->repository()->deleteById((int) $rule->getRedirectId());
        }
        $pages = Bootstrap::getObjectManager()->get(PageRepositoryInterface::class);
        foreach ($this->pageIds ?? [] as $pageId) {
            try {
                $pages->deleteById($pageId);
            } catch (NoSuchEntityException) {
                // Already gone.
            }
        }
        foreach ($this->files ?? [] as $file) {
            $this->varDirectory()->delete($file);
        }
        $this->prefix  = null;
        $this->files   = [];
        $this->pageIds = [];
    }

    /**
     * Validate a file and, if it is valid, import it, as the admin's two steps do. The validation is
     * "stop on error" with none allowed, the form's default.
     *
     * @param string[] $header
     * @param array<int, array<string, string>> $rows Cells by column; a missing cell is empty
     * @param string $behavior
     * @param string|null $validationStrategy Core's strategy; the default refuses on any error
     * @return array{valid: bool, imported: bool, errors: array<string, int[]>, import: Import}
     */
    private function runImport(
        array $header,
        array $rows,
        string $behavior,
        ?string $validationStrategy = null
    ): array {
        $file = 'mageos_redirect_b5/' . uniqid() . '.csv';
        $this->varDirectory()->writeFile($file, $this->csv($header, $rows));
        $this->files[] = $file;

        $objectManager = Bootstrap::getObjectManager();
        $import        = $objectManager->create(Import::class);
        $import->setData([
            'entity'                               => 'mageos_redirect',
            'behavior'                             => $behavior,
            Import::FIELD_NAME_VALIDATION_STRATEGY => $validationStrategy
                ?? ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR,
            Import::FIELD_NAME_ALLOWED_ERROR_COUNT => $validationStrategy === null ? 0 : 100,
            Import::FIELD_FIELD_SEPARATOR          => ',',
        ]);
        $source = $objectManager->create(Csv::class, ['file' => $file, 'directory' => $this->varDirectory()]);

        $valid    = $import->validateSource($source);
        $imported = $valid && $import->importSource();

        return [
            'valid'    => $valid,
            'imported' => $imported,
            'errors'   => $import->getErrorAggregator()->getRowsGroupedByErrorCode(),
            'import'   => $import,
        ];
    }

    /**
     * A row for a 301 to this test's `new` path for all store views, with overrides.
     *
     * @param string $path Appended to the test's prefix
     * @param array<string, string> $cells
     * @return array<string, string>
     */
    private function row(string $path, array $cells = []): array
    {
        return $cells + [
            'request_path'    => $this->prefix . $path,
            'target'          => $this->prefix . 'new',
            'redirect_type'   => '301',
            'store_view_code' => 'all',
            'not_found_only'  => '0',
            'is_active'       => '1',
            'expires_at'      => '',
            'comment'         => '',
            'source'          => 'manual',
        ];
    }

    /**
     * Export through core's Export model and read the rows under the prefix.
     *
     * @param mixed[] $filters The form's filter values
     * @return array{0: string[], 1: array<int, array<string, string>>, 2: string}
     */
    private function runExport(array $filters = []): array
    {
        $export = Bootstrap::getObjectManager()->create(Export::class);
        $export->setData([
            Export::FILTER_ELEMENT_GROUP => $filters,
            'entity'                     => 'mageos_redirect',
            'file_format'                => 'csv',
        ]);
        $text   = (string) $export->export();
        $lines  = $this->parseCsv($text);
        $header = array_shift($lines) ?? [];
        $rows   = [];
        foreach ($lines as $line) {
            $row = array_combine($header, array_pad($line, \count($header), ''));
            if (str_starts_with($row['request_path'], (string) $this->prefix)) {
                $rows[] = $row;
            }
        }

        return [$header, $rows, $text];
    }

    /**
     * Save a rule straight through the repository.
     *
     * @param string $path Appended to the test's prefix
     * @param array<string, mixed> $fields REST-named fields: target_path, store_ids, source, ...
     * @return RedirectInterface
     */
    private function saveRule(string $path, array $fields = []): RedirectInterface
    {
        /** @var RedirectInterface $rule */
        $rule = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        $rule->setRequestPath($this->prefix . $path);
        $rule->setTargetType(RedirectInterface::TARGET_TYPE_URL);
        $rule->setTargetPath($fields['target_path'] ?? $this->prefix . 'new');
        $rule->setRedirectType((int) ($fields['redirect_type'] ?? 301));
        $rule->setNotFoundOnly((bool) ($fields['not_found_only'] ?? false));
        $rule->setIsActive(true);
        $rule->setStoreIds($fields['store_ids'] ?? [0]);
        $rule->setSource($fields['source'] ?? RedirectInterface::SOURCE_MANUAL);
        $rule->setComment($fields['comment'] ?? null);

        return $this->repository()->save($rule);
    }

    /**
     * The rules whose path starts with the test's prefix, keyed by stored path then source.
     *
     * @return RedirectInterface[]
     */
    private function rulesUnder(): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $filter        = $objectManager->create(FilterBuilder::class)
            ->setField('request_path')
            ->setConditionType('like')
            ->setValue($this->prefix . '%')
            ->create();
        $criteria = $objectManager->create(SearchCriteriaBuilder::class)->addFilters([$filter])->create();

        $found = [];
        foreach ($this->repository()->getList($criteria)->getItems() as $rule) {
            $found[$rule->getRequestPath() . '|' . $rule->getSource()] = $rule;
        }
        ksort($found);

        return $found;
    }

    /**
     * The one rule with a path (appended to the prefix) and source; fails the test if absent.
     *
     * @param string $path
     * @param string $source
     * @return RedirectInterface
     */
    private function ruleAt(string $path, string $source = 'manual'): RedirectInterface
    {
        $rules = $this->rulesUnder();
        $key   = $this->prefix . $path . '|' . $source;
        $this->assertArrayHasKey(
            $key,
            $rules,
            'No rule "' . $key . '"; there are: ' . implode(', ', array_keys($rules))
        );

        return $rules[$key];
    }

    /**
     * A CMS page, active, for the given store views (0 = all); deleted again by finishRunning().
     *
     * @param string $identifier
     * @param int[] $storeIds
     * @return PageInterface
     */
    private function cmsPage(string $identifier, array $storeIds = [0]): PageInterface
    {
        $objectManager = Bootstrap::getObjectManager();
        $page          = $objectManager->get(PageFactory::class)->create();
        $page->setData([
            PageInterface::IDENTIFIER => $identifier,
            PageInterface::TITLE      => 'B5 ' . $identifier,
            PageInterface::CONTENT    => '<p>B5</p>',
            PageInterface::IS_ACTIVE  => 1,
            'stores'                  => $storeIds,
        ]);
        $saved           = $objectManager->get(PageRepositoryInterface::class)->save($page);
        $this->pageIds[] = (int) $saved->getId();

        return $saved;
    }

    /**
     * @return int
     */
    private function defaultStoreId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }

    /**
     * @return string
     */
    private function defaultStoreCode(): string
    {
        $store = Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView();

        return (string) $store->getCode();
    }

    /**
     * @return RedirectRepositoryInterface
     */
    private function repository(): RedirectRepositoryInterface
    {
        return Bootstrap::getObjectManager()->get(RedirectRepositoryInterface::class);
    }

    /**
     * @return WriteInterface
     */
    private function varDirectory(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
    }

    /**
     * CSV text, every cell quoted, cells in the header's order.
     *
     * @param string[] $header
     * @param array<int, array<string, string>> $rows
     * @return string
     */
    private function csv(array $header, array $rows): string
    {
        $quote = static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"';
        $lines = [implode(',', array_map($quote, $header))];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $column): string => $quote($row[$column] ?? ''),
                $header
            ));
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Parse CSV text into lines of cells.
     *
     * @param string $csv
     * @return array<int, string[]>
     */
    private function parseCsv(string $csv): array
    {
        $lines  = [];
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        while (($line = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if ($line !== [null]) {
                $lines[] = array_map('strval', $line);
            }
        }
        fclose($handle);

        return $lines;
    }
}

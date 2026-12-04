<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\CreatesCmsPages;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-16 (as changed by Mark, 2026-11-07): export → import (replace) gives the same rule
 * set, expires_at included, for rules whose date has not passed; a row whose expires_at has passed
 * is refused like any invalid row; an invalid row refuses the whole file; an unknown store code is
 * refused. Also AC-38's CSV round trip of expires_at.
 *
 * §6.4 refuses every past expires_at, an expired and deactivated rule's included, so the round trip
 * uses only future dates.
 *
 * Through core's own Export and Import models with the entity code `mageos_redirect` (§6.13), as
 * System › Data Transfer drives them: validateSource() and then importSource(). The CSV columns and
 * the target forms are §6.9's.
 *
 * Behaviours are §6.14's: `append` (Add/Update), `replace`, `delete`. Booleans are exported as 1/0
 * and imported as 1/0/yes/no/true/false (an empty cell: not_found_only 0, is_active 1) — §6.14.
 *
 * Replace, by §6.14, deletes the stored rules no row matches, among the `source` values present in
 * the file only: so it reaches every manual (and, when the file lists automatic rows, automatic) rule
 * in the database, not just this test's. The class therefore runs under database isolation, and its
 * assertions look only at this test's own prefix, so they do not depend on the rollback for
 * correctness; the rollback is what restores the rules the replace deleted elsewhere. For the same
 * reason tearDown() does not clean up through the database (a refused import may have rolled back a
 * nested transaction, after which the adapter refuses further statements).
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac16ImportExportTest extends TestCase
{
    use CreatesCmsPages;
    use ManagesRules;

    private const ENTITY = 'mageos_redirect';

    private const STOP_ON_ERROR = ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR;

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source', 'sort_order',
    ];

    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * Files this test wrote under var/, relative to it.
     *
     * @var string[]|null
     */
    private ?array $files = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac16-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->files ?? [] as $file) {
            $this->varDirectory()->delete($file);
        }
        $this->files = [];
        // Rules and pages go with the isolation rollback; see the class docblock.
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * Every target form, both stages, a pattern, an inactive rule, an automatic one, expiry and a
     * comment that needs quoting: exported, the store's rules then changed and one deleted, the file
     * imported with replace — the rules are as they were.
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    public function testExportThenImportReplaceGivesTheSameRuleSet(): void
    {
        $storage   = DataFixtureStorageManager::getStorage();
        $sku       = (string) $storage->get('product')->getSku();
        $category  = (int) $storage->get('category')->getId();
        $page      = $this->cmsPage($this->prefix . 'page');
        $expiresAt = gmdate('Y-m-d H:i:s', (int) strtotime('+30 days'));
        $default   = $this->defaultStore();

        $url = $this->rule([
            'request_path' => $this->prefix . 'url',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [(int) $default->getId()],
            'expires_at'   => $expiresAt,
            'comment'      => 'Moved, "for good"',
        ]);
        $product = $this->rule([
            'request_path'     => $this->prefix . 'product',
            'target_type'      => RedirectInterface::TARGET_TYPE_PRODUCT,
            'target_path'      => null,
            'target_entity_id' => (int) $storage->get('product')->getId(),
        ]);
        $this->rule([
            'request_path'     => $this->prefix . 'category',
            'target_type'      => RedirectInterface::TARGET_TYPE_CATEGORY,
            'target_path'      => null,
            'target_entity_id' => $category,
            'redirect_type'    => 302,
            'not_found_only'   => true,
        ]);
        $this->rule([
            'request_path'     => $this->prefix . 'cms',
            'target_type'      => RedirectInterface::TARGET_TYPE_CMS_PAGE,
            'target_path'      => null,
            'target_entity_id' => (int) $page->getId(),
            'redirect_type'    => 307,
            'is_active'        => false,
        ]);
        $this->rule([
            'request_path'   => $this->prefix . 'w/*',
            'target_path'    => $this->prefix . 'new/$1',
            'redirect_type'  => 308,
            'not_found_only' => true,
        ]);
        $this->rule([
            'request_path'   => $this->prefix . 'auto',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
            'source'         => RedirectInterface::SOURCE_AUTO,
        ]);
        $before = $this->snapshot();

        [$header, $rows] = $this->exported();
        $this->assertEqualsCanonicalizing(self::COLUMNS, $header, 'The CSV columns (§6.9).');
        $this->assertCount(\count($before), $rows, 'Every rule is exported.');
        $byPath = array_column($rows, null, 'request_path');
        $this->assertSame($this->prefix . 'new', $byPath[$this->prefix . 'url']['target'] ?? null);
        $this->assertSame($default->getCode(), $byPath[$this->prefix . 'url']['store_view_code'] ?? null);
        $this->assertSame($expiresAt, $byPath[$this->prefix . 'url']['expires_at'] ?? null, 'expires_at, UTC.');
        $this->assertSame('product:' . $sku, $byPath[$this->prefix . 'product']['target'] ?? null);
        $this->assertSame('all', $byPath[$this->prefix . 'product']['store_view_code'] ?? null);
        // The export writes the name path by default, so the cell is not compared: what it resolves to is,
        // after the re-import below.
        $this->assertStringStartsWith('category:', $byPath[$this->prefix . 'category']['target'] ?? '');
        $this->assertSame('cms_page:' . $page->getIdentifier(), $byPath[$this->prefix . 'cms']['target'] ?? null);
        $this->assertSame('auto', $byPath[$this->prefix . 'auto']['source'] ?? null);
        $this->assertSame('1', $byPath[$this->prefix . 'category']['not_found_only'] ?? null, 'Booleans are 1/0.');
        $this->assertSame('0', $byPath[$this->prefix . 'url']['not_found_only'] ?? null);
        $this->assertSame('0', $byPath[$this->prefix . 'cms']['is_active'] ?? null);
        $this->assertSame('1', $byPath[$this->prefix . 'url']['is_active'] ?? null);

        $changed = $this->rules()->getById((int) $url->getRedirectId());
        $changed->setTargetPath($this->prefix . 'elsewhere');
        $changed->setComment('changed');
        $changed->setExpiresAt(gmdate('Y-m-d H:i:s', (int) strtotime('+90 days')));
        $this->rules()->save($changed);
        $this->rules()->deleteById((int) $product->getRedirectId());
        $this->assertNotSame($before, $this->snapshot(), 'The store\'s rules changed before the import.');

        $import = $this->import($this->csv($header, $rows), Import::BEHAVIOR_REPLACE);
        $this->assertTrue($import['valid'], 'The exported file validates: ' . $import['errors']);
        $this->assertTrue($import['imported'], 'The import ran.');

        $this->assertSame($before, $this->snapshot());
        $resolved = $this->rulesUnder((string) $this->prefix)[$this->prefix . 'category|manual|0'] ?? null;
        $this->assertSame(RedirectInterface::TARGET_TYPE_CATEGORY, $resolved?->getTargetType());
        $this->assertSame($category, $resolved?->getTargetEntityId());
    }

    /**
     * §6.14: yes/no/true/false are read as booleans, and an empty cell means not_found_only 0 and
     * is_active 1.
     *
     * @return void
     */
    public function testBooleanSpellingsAreRead(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'a', 'not_found_only' => 'yes', 'is_active' => 'no']),
            $this->row(['request_path' => $this->prefix . 'b', 'not_found_only' => 'TRUE', 'is_active' => 'false']),
            $this->row(['request_path' => $this->prefix . 'c', 'not_found_only' => '', 'is_active' => '']),
        ]), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $rules = $this->rulesUnder((string) $this->prefix);
        $key   = static fn (string $path): string => $path . '|manual|0';
        $this->assertTrue($rules[$key($this->prefix . 'a')]->getNotFoundOnly());
        $this->assertFalse($rules[$key($this->prefix . 'a')]->getIsActive());
        $this->assertTrue($rules[$key($this->prefix . 'b')]->getNotFoundOnly());
        $this->assertFalse($rules[$key($this->prefix . 'b')]->getIsActive());
        $this->assertFalse($rules[$key($this->prefix . 'c')]->getNotFoundOnly());
        $this->assertTrue($rules[$key($this->prefix . 'c')]->getIsActive());
    }

    /**
     * §6.14: replace deletes the stored rules no row matches, among the sources present in the file
     * only: a file of manual rows removes an unlisted manual rule and leaves an automatic one alone.
     *
     * @return void
     */
    public function testReplaceDeletesUnlistedRulesOfTheFilesSourcesOnly(): void
    {
        $this->rule(['request_path' => $this->prefix . 'unlisted', 'target_path' => $this->prefix . 'new']);
        $auto = $this->rule([
            'request_path'   => $this->prefix . 'auto',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
            'source'         => RedirectInterface::SOURCE_AUTO,
        ]);

        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'listed']),
        ]), Import::BEHAVIOR_REPLACE);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $paths = array_map(
            static fn (RedirectInterface $rule): string => $rule->getRequestPath(),
            array_values($this->rulesUnder((string) $this->prefix))
        );
        sort($paths);
        $this->assertSame([$this->prefix . 'auto', $this->prefix . 'listed'], $paths);
        $this->assertSame(
            $this->prefix . 'auto',
            $this->rules()->getById((int) $auto->getRedirectId())->getRequestPath()
        );
    }

    /**
     * §6.14: a delete row matches a rule's exact (path, source, store set); one that matches none
     * refuses the file. A delete row needs only request_path and store_view_code.
     *
     * @return void
     */
    public function testDeleteRowsRemoveTheMatchingRuleAndRefuseWhenNoneMatches(): void
    {
        $this->rule(['request_path' => $this->prefix . 'gone', 'target_path' => $this->prefix . 'new']);
        $kept = $this->rule(['request_path' => $this->prefix . 'kept', 'target_path' => $this->prefix . 'new']);

        $refused = $this->import($this->csv(['request_path', 'store_view_code'], [
            ['request_path' => $this->prefix . 'gone', 'store_view_code' => 'all'],
            ['request_path' => $this->prefix . 'never-existed', 'store_view_code' => 'all'],
        ]), Import::BEHAVIOR_DELETE);
        $this->assertFalse($refused['valid'], 'A row matching no rule refuses the file.');
        $this->assertCount(2, $this->rulesUnder((string) $this->prefix), 'Nothing was deleted.');

        $result = $this->import($this->csv(['request_path', 'store_view_code'], [
            ['request_path' => $this->prefix . 'gone', 'store_view_code' => 'all'],
        ]), Import::BEHAVIOR_DELETE);
        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $left = array_values($this->rulesUnder((string) $this->prefix));
        $this->assertCount(1, $left);
        $this->assertSame((int) $kept->getRedirectId(), (int) $left[0]->getRedirectId());
    }

    /**
     * One invalid row refuses the file: the valid row beside it is not written either.
     *
     * @return void
     */
    public function testAnInvalidRowRefusesTheWholeFile(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'valid']),
            $this->row(['request_path' => $this->prefix . 'invalid', 'redirect_type' => '999']),
        ]), Import::BEHAVIOR_REPLACE);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported'], 'Nothing was imported.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Not even the valid row.');
    }

    /**
     * A row whose expires_at has passed is an invalid row: the whole file is refused, the valid row
     * beside it included.
     *
     * @return void
     */
    public function testARowWhoseExpiryHasPassedRefusesTheWholeFile(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row([
                'request_path' => $this->prefix . 'valid',
                'expires_at'   => gmdate('Y-m-d H:i:s', (int) strtotime('+30 days')),
            ]),
            $this->row(['request_path' => $this->prefix . 'passed', 'expires_at' => '2000-01-01 00:00:00']),
        ]), Import::BEHAVIOR_REPLACE);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported'], 'Nothing was imported.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Not even the valid row.');
    }

    /**
     * @return void
     */
    public function testAnUnknownStoreCodeIsRefused(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'old', 'store_view_code' => 'no_such_store_' . uniqid()]),
        ]), Import::BEHAVIOR_REPLACE);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertNotSame('', $result['errors'], 'The refusal says why.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix));
    }

    /**
     * Export every rule and keep this test's rows, as [header, rows keyed by column].
     *
     * @return array{0: string[], 1: array<int, array<string, string>>}
     */
    private function exported(): array
    {
        $export = Bootstrap::getObjectManager()->create(Export::class);
        $export->setData([
            Export::FILTER_ELEMENT_GROUP => [],
            'entity'                     => self::ENTITY,
            'file_format'                => 'csv',
        ]);
        $lines  = $this->parseCsv((string) $export->export());
        $header = array_shift($lines) ?? [];
        $rows   = [];
        foreach ($lines as $line) {
            $row = array_combine($header, array_pad($line, \count($header), ''));
            if (str_starts_with((string) ($row['request_path'] ?? ''), (string) $this->prefix)) {
                $rows[] = $row;
            }
        }

        return [$header, $rows];
    }

    /**
     * Run an import as the admin's Data Transfer page does: validate the whole file, and import only
     * if it validated. Validation stops on the first error and allows none.
     *
     * @param string $csv
     * @param string $behaviour
     * @return array{valid: bool, imported: bool, errors: string}
     */
    private function import(string $csv, string $behaviour): array
    {
        $file = 'mageos_redirect_acceptance/' . uniqid() . '.csv';
        $this->varDirectory()->writeFile($file, $csv);
        $this->files[] = $file;

        $import = Bootstrap::getObjectManager()->create(Import::class);
        $import->setData([
            'entity'                               => self::ENTITY,
            'behavior'                             => $behaviour,
            Import::FIELD_NAME_VALIDATION_STRATEGY => self::STOP_ON_ERROR,
            Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
            Import::FIELD_FIELD_SEPARATOR          => ',',
        ]);
        $source = Bootstrap::getObjectManager()->create(Csv::class, [
            'file'      => $file,
            'directory' => $this->varDirectory(),
        ]);

        $valid    = $import->validateSource($source);
        $imported = $valid && $import->importSource();
        $errors   = [];
        foreach ($import->getErrorAggregator()->getAllErrors() as $error) {
            $errors[] = 'row ' . $error->getRowNumber() . ': ' . $error->getErrorMessage();
        }

        return ['valid' => $valid, 'imported' => $imported, 'errors' => implode('; ', $errors)];
    }

    /**
     * A CSV row for a 301 to this test's `new` path in all store views, with overrides.
     *
     * @param array<string, string> $cells
     * @return array<string, string>
     */
    private function row(array $cells): array
    {
        return $cells + [
            'target'          => $this->prefix . 'new',
            'redirect_type'   => '301',
            'store_view_code' => 'all',
            'not_found_only'  => '0',
            'is_active'       => '1',
            'expires_at'      => '',
            'comment'         => '',
            'source'          => RedirectInterface::SOURCE_MANUAL,
            'sort_order'      => '',
        ];
    }

    /**
     * Write CSV text: the header, then each row's cells in the header's order.
     *
     * @param string[] $header
     * @param array<int, array<string, string>> $rows
     * @return string
     */
    private function csv(array $header, array $rows): string
    {
        $lines = [$this->csvLine($header)];
        foreach ($rows as $row) {
            $lines[] = $this->csvLine(array_map(static fn (string $column): string => $row[$column] ?? '', $header));
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * One CSV line, every cell quoted.
     *
     * @param string[] $cells
     * @return string
     */
    private function csvLine(array $cells): string
    {
        return implode(',', array_map(
            static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"',
            $cells
        ));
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

    /**
     * This test's rules as comparable data, keyed by path, source and store views.
     *
     * @return array<string, array<string, mixed>>
     */
    private function snapshot(): array
    {
        return array_map(static fn (RedirectInterface $rule): array => [
            'target_type'      => $rule->getTargetType(),
            'target_path'      => $rule->getTargetPath(),
            'target_entity_id' => $rule->getTargetEntityId(),
            'redirect_type'    => $rule->getRedirectType(),
            'not_found_only'   => $rule->getNotFoundOnly(),
            'is_active'        => $rule->getIsActive(),
            'expires_at'       => $rule->getExpiresAt(),
            'comment'          => $rule->getComment(),
        ], $this->rulesUnder((string) $this->prefix));
    }

    /**
     * @return StoreInterface
     */
    private function defaultStore(): StoreInterface
    {
        return Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView();
    }

    /**
     * @return WriteInterface
     */
    private function varDirectory(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}

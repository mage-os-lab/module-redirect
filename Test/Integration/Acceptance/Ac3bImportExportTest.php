<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §9 Phase 3b: CSV carries a `sort_order` column (§6.9 changes). Export writes it; import reads
 * it; an empty cell means the source's default (manual 0, automatic 10); a negative or non-integer
 * cell refuses the file; a 303 refuses the file (the type is never offered by a save path).
 *
 * Built like Ac16: core's Export and Import models, entity `mageos_redirect`, database isolation on
 * (a replace import deletes unlisted rules elsewhere), assertions only on this test's prefix.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac3bImportExportTest extends TestCase
{
    use ManagesRules;
    use PriorityRules;

    private const ENTITY = 'mageos_redirect';

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source', 'sort_order',
    ];

    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * @var string[]|null
     */
    private ?array $files = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac3b-' . uniqid() . '/';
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
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * Export carries the column and each rule's value; a replace import of the export, after the
     * rules were changed, restores the priorities.
     *
     * @return void
     */
    public function testExportThenImportReplaceKeepsThePriorities(): void
    {
        $target = $this->prefix . 'n';
        $seven  = $this->priorityRule(['request_path' => $this->prefix . 'seven', 'target_path' => $target], 7);
        $zero   = $this->priorityRule(['request_path' => $this->prefix . 'zero', 'target_path' => $target], null);
        $this->priorityRule([
            'request_path'   => $this->prefix . 'auto',
            'target_path'    => $this->prefix . 'n',
            'not_found_only' => true,
            'source'         => RedirectInterface::SOURCE_AUTO,
        ], 4);

        [$header, $rows] = $this->exported();
        $this->assertContains('sort_order', $header, 'The CSV has a sort_order column.');
        $byPath = array_column($rows, null, 'request_path');
        $this->assertSame('7', $byPath[$this->prefix . 'seven']['sort_order'] ?? null);
        $this->assertSame('0', $byPath[$this->prefix . 'zero']['sort_order'] ?? null);
        $this->assertSame('4', $byPath[$this->prefix . 'auto']['sort_order'] ?? null);

        $changed = $this->rules()->getById((int) $seven->getRedirectId());
        $changed->setSortOrder(99);
        $this->rules()->save($changed);
        $this->rules()->deleteById((int) $zero->getRedirectId());

        $import = $this->import($this->csv($header, $rows), Import::BEHAVIOR_REPLACE);
        $this->assertTrue($import['imported'], 'Imported: ' . $import['errors']);

        $this->assertSame(
            ['auto' => 4, 'seven' => 7, 'zero' => 0],
            $this->priorities(),
            'The priorities as exported.'
        );
    }

    /**
     * An explicit cell is stored as given.
     *
     * @return void
     */
    public function testACellValueIsImported(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'five', 'sort_order' => '5']),
        ]), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame(['five' => 5], $this->priorities());
    }

    /**
     * An empty cell is the source's default: manual 0, automatic 10.
     *
     * @return void
     */
    public function testAnEmptyCellGetsTheSourcesDefault(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'manual', 'sort_order' => '']),
            $this->row([
                'request_path'   => $this->prefix . 'auto',
                'sort_order'     => '',
                'source'         => RedirectInterface::SOURCE_AUTO,
                'not_found_only' => '1',
            ]),
        ]), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame(['auto' => 10, 'manual' => 0], $this->priorities());
    }

    /**
     * A negative or non-integer cell is an invalid row, so the whole file is refused.
     *
     * @dataProvider badCells
     * @param string $cell
     * @return void
     */
    #[DataProvider('badCells')]
    public function testANegativeOrNonIntegerCellRefusesTheFile(string $cell): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'valid']),
            $this->row(['request_path' => $this->prefix . 'bad', 'sort_order' => $cell]),
        ]), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported'], 'Nothing was imported.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Not even the valid row.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badCells(): array
    {
        return ['negative' => ['-1'], 'decimal' => ['1.5'], 'text' => ['abc']];
    }

    /**
     * A 303 is never offered by CSV.
     *
     * @return void
     */
    public function testA303RowRefusesTheFile(): void
    {
        $result = $this->import($this->csv(self::COLUMNS, [
            $this->row(['request_path' => $this->prefix . 'valid']),
            $this->row(['request_path' => $this->prefix . 'see-other', 'redirect_type' => '303']),
        ]), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported'], 'Nothing was imported.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix));
    }

    /**
     * This test's rules' priorities, keyed by the path after the prefix.
     *
     * @return array<string, int>
     */
    private function priorities(): array
    {
        $priorities = [];
        foreach ($this->rulesUnder((string) $this->prefix) as $rule) {
            $priorities[substr($rule->getRequestPath(), \strlen((string) $this->prefix))] = $rule->getSortOrder();
        }
        ksort($priorities);

        return $priorities;
    }

    /**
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
     * @param string $csv
     * @param string $behaviour
     * @return array{valid: bool, imported: bool, errors: string}
     */
    private function import(string $csv, string $behaviour): array
    {
        $file = 'mageos_redirect_acceptance/' . uniqid() . '.csv';
        $this->varDirectory()->writeFile($file, $csv);
        $this->files[] = $file;

        $stopOnError = ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR;
        $import      = Bootstrap::getObjectManager()->create(Import::class);
        $import->setData([
            'entity'                               => self::ENTITY,
            'behavior'                             => $behaviour,
            Import::FIELD_NAME_VALIDATION_STRATEGY => $stopOnError,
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
     * @return WriteInterface
     */
    private function varDirectory(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}

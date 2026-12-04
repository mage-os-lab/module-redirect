<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\AdminNotification\Model\ResourceModel\Inbox\CollectionFactory as InboxCollectionFactory;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Notification\MessageInterface;
use Magento\ImportExport\Model\Export;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\Store\Model\Store;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §9 Phase 3b, "CSV categories" and "Ambiguous paths on export" (Mark, 2026-12-01).
 *
 * Import: a category target is a name path (from the store root's name, `/`-separated, `\/` inside a
 * name, letter case ignored, store-0 names) or `category:<id>` (`category:0` is category 0); an unknown
 * or ambiguous path refuses the file, naming the path or both IDs. Export: "Category targets as"
 * name path (default) or ID; category 0 is `category:0` in both; in name-path mode an ambiguous
 * category is written as an ID and exactly one Major admin notification is added.
 *
 * Categories are real, saved at store 0 (BuildsCatalog). Imports use "Add/Update" only: the rules are
 * committed (database isolation is off), and tearDown() removes them and the notifications.
 *
 * The export screen's choice travels as the export filter `category_targets`, values `path` (the
 * default, also when empty or absent) and `id` (the lead's brief; §9 doesn't name them).
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bCsvCategoryTest extends AutomaticTestCase
{
    private const ENTITY = 'mageos_redirect';

    /**
     * The export filter that carries "Category targets as".
     */
    private const MODE_FIELD = 'category_targets';

    private const MODE_NAME_PATH = 'path';

    private const MODE_ID = 'id';

    private const NOTICE_TITLE = 'Some category targets were exported as IDs';

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source', 'sort_order',
    ];

    /**
     * Highest notification ID that existed before the test.
     *
     * @var int|null
     */
    private ?int $inboxBaseline = 0;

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
        $this->inboxBaseline = $this->highestNoticeId();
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
        foreach ($this->notices() as $notice) {
            if ((int) $notice->getId() > (int) $this->inboxBaseline) {
                $notice->delete();
            }
        }
        parent::tearDown();
    }

    // ---- Import ----

    /**
     * @dataProvider caseForms
     * @param bool $upperCase
     * @return void
     */
    #[DataProvider('caseForms')]
    public function testANamePathImportsToTheRightCategory(bool $upperCase): void
    {
        $category = $this->category('a');
        $path     = $this->namePath([$category->getName()]);

        $result = $this->importTargets([$upperCase ? strtoupper($path) : $path]);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame([(int) $category->getId()], $this->importedCategoryIds());
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function caseForms(): array
    {
        return ['as written' => [false], 'upper case' => [true]];
    }

    /**
     * A nested path, with a `/` inside one name written as `\/`.
     *
     * @return void
     */
    public function testANestedPathWithAnEscapedSlashImports(): void
    {
        $parent = $this->category('a');
        $child  = $this->category('b', (int) $parent->getId());
        $child  = $this->rename($child, $this->keyBase() . ' x/y');
        $path   = $this->namePath([$parent->getName(), $child->getName()]);
        $this->assertStringContainsString('x\\/y', $path, 'Precondition: the slash is escaped.');

        $result = $this->importTargets([$path]);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame([(int) $child->getId()], $this->importedCategoryIds());
    }

    /**
     * @return void
     */
    public function testAnIdImports(): void
    {
        $category = $this->category('a');

        $result = $this->importTargets([(string) $category->getId()]);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame([(int) $category->getId()], $this->importedCategoryIds());
    }

    /**
     * @return void
     */
    public function testCategoryZeroImportsForAnAllStoreViewsRule(): void
    {
        $result = $this->importTargets(['0']);

        $this->assertTrue($result['imported'], 'Imported: ' . $result['errors']);
        $this->assertSame([0], $this->importedCategoryIds());
    }

    /**
     * @return void
     */
    public function testAnUnknownPathRefusesTheFileNamingThePath(): void
    {
        $this->category('a');
        $path = $this->namePath([$this->keyBase() . ' nowhere']);

        $result = $this->importTargets([$path]);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported']);
        $this->assertStringContainsString($path, $result['errors'], 'The message names the path.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Nothing was stored.');
    }

    /**
     * @return void
     */
    public function testAnAmbiguousPathRefusesTheFileNamingBothIds(): void
    {
        [$first, $second] = $this->ambiguousPair();
        $path             = $this->namePath([$first->getName()]);

        $result = $this->importTargets([$path]);

        $this->assertFalse($result['valid'], 'The file is refused.');
        $this->assertFalse($result['imported']);
        $this->assertStringContainsString((string) $first->getId(), $result['errors'], 'Names the first ID.');
        $this->assertStringContainsString((string) $second->getId(), $result['errors'], 'Names the second ID.');
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Nothing was stored.');
    }

    // ---- Export ----

    /**
     * @return void
     */
    public function testExportInIdModeWritesTheId(): void
    {
        $category = $this->category('a');
        $this->categoryRule('one', (int) $category->getId());

        $rows = $this->exportedByPath(self::MODE_ID);

        $this->assertSame('category:' . $category->getId(), $rows['one']['target'] ?? null);
    }

    /**
     * Name path is the default: with no choice, and with it chosen, the same.
     *
     * @dataProvider nameModes
     * @param string|null $mode
     * @return void
     */
    #[DataProvider('nameModes')]
    public function testExportInNamePathModeWritesTheNamePath(?string $mode): void
    {
        $parent = $this->category('a');
        $child  = $this->category('b', (int) $parent->getId());
        $this->categoryRule('one', (int) $child->getId());

        $rows = $this->exportedByPath($mode);

        $this->assertSame(
            'category:' . $this->namePath([$parent->getName(), $child->getName()]),
            $rows['one']['target'] ?? null
        );
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function nameModes(): array
    {
        return ['no choice (default)' => [null], 'chosen' => [self::MODE_NAME_PATH]];
    }

    /**
     * Category 0 is `category:0` in both modes.
     *
     * @dataProvider allModes
     * @param string|null $mode
     * @return void
     */
    #[DataProvider('allModes')]
    public function testCategoryZeroIsWrittenAsAnIdInEveryMode(?string $mode): void
    {
        $this->categoryRule('zero', 0);

        $rows = $this->exportedByPath($mode);

        $this->assertSame('category:0', $rows['zero']['target'] ?? null);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function allModes(): array
    {
        return [
            'default'   => [null],
            'name path' => [self::MODE_NAME_PATH],
            'id'        => [self::MODE_ID],
        ];
    }

    /**
     * In name-path mode an ambiguous category is written as an ID (an unambiguous one stays a name
     * path), and exactly one Major notification is added, with the §9 title and a text naming the
     * count and the IDs.
     *
     * @return void
     */
    public function testAnAmbiguousCategoryIsExportedAsAnIdWithOneMajorNotification(): void
    {
        [$first, $second] = $this->ambiguousPair();
        $plain            = $this->category('plain');
        $this->categoryRule('first', (int) $first->getId());
        $this->categoryRule('second', (int) $second->getId());
        $this->categoryRule('plain', (int) $plain->getId());
        $before = $this->noticesAbove((int) $this->inboxBaseline);

        $rows = $this->exportedByPath(self::MODE_NAME_PATH);

        $this->assertSame('category:' . $first->getId(), $rows['first']['target'] ?? null);
        $this->assertSame('category:' . $second->getId(), $rows['second']['target'] ?? null);
        $this->assertSame(
            'category:' . $this->namePath([$plain->getName()]),
            $rows['plain']['target'] ?? null,
            'An unambiguous category is still a name path.'
        );
        $added = array_values(array_diff_key($this->noticesAbove((int) $this->inboxBaseline), $before));
        $this->assertCount(1, $added, 'Exactly one notification was added.');
        $this->assertSame(self::NOTICE_TITLE, $added[0]['title']);
        $this->assertSame(MessageInterface::SEVERITY_MAJOR, $added[0]['severity'], 'Major severity.');
        $this->assertStringContainsString('2 redirects', $added[0]['description'], 'The count.');
        $this->assertStringContainsString((string) $first->getId(), $added[0]['description'], 'First ID.');
        $this->assertStringContainsString((string) $second->getId(), $added[0]['description'], 'Second ID.');
        $this->assertStringNotContainsString(
            '(category IDs ' . $plain->getId() . ')',
            $added[0]['description'],
            'The unambiguous category is not listed.'
        );
    }

    /**
     * ID mode needs no warning: nothing is ambiguous about an ID.
     *
     * @return void
     */
    public function testNoNotificationInIdMode(): void
    {
        [$first, $second] = $this->ambiguousPair();
        $this->categoryRule('first', (int) $first->getId());
        $this->categoryRule('second', (int) $second->getId());

        $rows = $this->exportedByPath(self::MODE_ID);

        $this->assertSame('category:' . $first->getId(), $rows['first']['target'] ?? null);
        $this->assertSame([], $this->noticesAbove((int) $this->inboxBaseline), 'No notification.');
    }

    /**
     * @return void
     */
    public function testNoNotificationWhenNothingIsAmbiguous(): void
    {
        $category = $this->category('a');
        $this->categoryRule('one', (int) $category->getId());
        $this->categoryRule('zero', 0);

        $this->exportedByPath(self::MODE_NAME_PATH);

        $this->assertSame([], $this->noticesAbove((int) $this->inboxBaseline), 'No notification.');
    }

    // ---- Round trip ----

    /**
     * A name-path export that includes an ambiguous category imports back to the same targets.
     *
     * @return void
     */
    public function testANamePathExportWithAnAmbiguousCategoryImportsBack(): void
    {
        [$first, $second] = $this->ambiguousPair();
        $plain            = $this->category('plain');
        $parent           = $this->category('parent');
        $nested           = $this->category('nested', (int) $parent->getId());
        $expected         = [
            'first'  => (int) $first->getId(),
            'second' => (int) $second->getId(),
            'plain'  => (int) $plain->getId(),
            'nested' => (int) $nested->getId(),
            'zero'   => 0,
        ];
        foreach ($expected as $path => $categoryId) {
            $this->categoryRule($path, $categoryId);
        }

        [$header, $rows] = $this->exported(self::MODE_NAME_PATH);
        foreach (array_keys($expected) as $path) {
            $this->rules()->deleteById(
                (int) $this->rulesUnder((string) $this->prefix)[$this->prefix . $path . '|manual|0']->getRedirectId()
            );
        }
        $this->assertSame([], $this->rulesUnder((string) $this->prefix), 'Precondition: the rules are gone.');

        $result = $this->import($this->csv($header, $rows), Import::BEHAVIOR_ADD_UPDATE);

        $this->assertTrue($result['imported'], 'The export imports back: ' . $result['errors']);
        $actual = [];
        foreach ($this->rulesUnder((string) $this->prefix) as $rule) {
            $actual[substr($rule->getRequestPath(), \strlen((string) $this->prefix))] = $rule->getTargetEntityId();
        }
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual, 'The same targets.');
    }

    // ---- Helpers ----

    /**
     * Two categories with one name path: same parent, same name (their URL keys differ).
     *
     * @return CategoryInterface[]
     */
    private function ambiguousPair(): array
    {
        $first  = $this->category('dup-a');
        $second = $this->category('dup-b');
        $name   = $this->keyBase() . ' dup';

        return [$this->rename($first, $name), $this->rename($second, $name)];
    }

    /**
     * Rename a category at store 0, keeping its URL key.
     *
     * @param CategoryInterface $category
     * @param string $name
     * @return CategoryInterface
     */
    private function rename(CategoryInterface $category, string $name): CategoryInterface
    {
        $repository = Bootstrap::getObjectManager()->get(CategoryRepositoryInterface::class);

        return $this->atStore(Store::DEFAULT_STORE_ID, static function () use ($repository, $category, $name) {
            $loaded = $repository->get((int) $category->getId(), Store::DEFAULT_STORE_ID);
            $loaded->setName($name);

            return $repository->save($loaded);
        });
    }

    /**
     * A name path from the store root's name, the names escaped as core's CategoryProcessor reads them.
     *
     * @param string[] $names Category names below the root, outermost first
     * @return string
     */
    private function namePath(array $names): string
    {
        $root = Bootstrap::getObjectManager()->get(CategoryRepositoryInterface::class)
            ->get($this->rootCategoryId(), Store::DEFAULT_STORE_ID)->getName();

        return implode('/', array_map(
            static fn (string $name): string => str_replace('/', '\\/', $name),
            [(string) $root, ...$names]
        ));
    }

    /**
     * A manual rule to a category, for all store views.
     *
     * @param string $path Request path after the prefix
     * @param int $categoryId
     * @return RedirectInterface
     */
    private function categoryRule(string $path, int $categoryId): RedirectInterface
    {
        return $this->rule([
            'request_path'     => $this->prefix . $path,
            'target_type'      => RedirectInterface::TARGET_TYPE_CATEGORY,
            'target_path'      => null,
            'target_entity_id' => $categoryId,
            'store_ids'        => [0],
        ]);
    }

    /**
     * The target IDs of the categories this test's imported rules point to.
     *
     * @return int[]
     */
    private function importedCategoryIds(): array
    {
        $ids = [];
        foreach ($this->rulesUnder((string) $this->prefix) as $rule) {
            $this->assertSame(RedirectInterface::TARGET_TYPE_CATEGORY, $rule->getTargetType());
            $ids[] = (int) $rule->getTargetEntityId();
        }
        sort($ids);

        return $ids;
    }

    /**
     * Import one row per target, each an all-store-views 301.
     *
     * @param string[] $targets Name paths or IDs
     * @return array{valid: bool, imported: bool, errors: string}
     */
    private function importTargets(array $targets): array
    {
        $rows = [];
        foreach ($targets as $index => $target) {
            $rows[] = $this->row([
                'request_path' => $this->prefix . 'r' . $index,
                'target'       => 'category:' . $target,
            ]);
        }

        return $this->import($this->csv(self::COLUMNS, $rows), Import::BEHAVIOR_ADD_UPDATE);
    }

    /**
     * This test's exported rows, keyed by the request path after the prefix.
     *
     * @param string|null $mode Null sends no choice
     * @return array<string, array<string, string>>
     */
    private function exportedByPath(?string $mode): array
    {
        $byPath = [];
        foreach ($this->exported($mode)[1] as $row) {
            $byPath[substr($row['request_path'], \strlen((string) $this->prefix))] = $row;
        }

        return $byPath;
    }

    /**
     * Export every rule and keep this test's rows, as [header, rows keyed by column].
     *
     * @param string|null $mode
     * @return array{0: string[], 1: array<int, array<string, string>>}
     */
    private function exported(?string $mode): array
    {
        $export = Bootstrap::getObjectManager()->create(Export::class);
        $export->setData([
            Export::FILTER_ELEMENT_GROUP => $mode === null ? [] : [self::MODE_FIELD => $mode],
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
            $errors[] = 'row ' . $error->getRowNumber() . ': ' . $error->getErrorMessage()
                . ' ' . $error->getErrorDescription();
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
     * Admin notifications with the module's title.
     *
     * @return \Magento\AdminNotification\Model\Inbox[]
     */
    private function notices(): array
    {
        $collection = Bootstrap::getObjectManager()->get(InboxCollectionFactory::class)->create();
        $collection->addFieldToFilter('title', self::NOTICE_TITLE);

        return array_values($collection->getItems());
    }

    /**
     * @return int
     */
    private function highestNoticeId(): int
    {
        $highest = 0;
        foreach ($this->notices() as $notice) {
            $highest = max($highest, (int) $notice->getId());
        }

        return $highest;
    }

    /**
     * The module's notifications newer than the baseline, keyed by ID.
     *
     * @param int $baseline
     * @return array<int, array{title: string, severity: int, description: string}>
     */
    private function noticesAbove(int $baseline): array
    {
        $found = [];
        foreach ($this->notices() as $notice) {
            if ((int) $notice->getId() > $baseline) {
                $found[(int) $notice->getId()] = [
                    'title'       => (string) $notice->getTitle(),
                    'severity'    => (int) $notice->getSeverity(),
                    'description' => (string) $notice->getDescription(),
                ];
            }
        }

        return $found;
    }

    /**
     * @return WriteInterface
     */
    private function varDirectory(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}

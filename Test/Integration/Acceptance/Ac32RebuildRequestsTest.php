<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Test\Integration\Fixture\RebuildRequestSpy;
use MageOS\Redirect\Test\Integration\Fixture\SeoTestCase;
use MageOS\Seo\Api\Sitemap\RebuildRequesterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * PLAN-I §7 AC-32, rebuilds: saving, deleting, activating or deactivating an always-apply rule, or
 * changing its path, store views or stage, asks Seo for one `ALL_TYPES` rebuild; a change to the
 * target alone, and any 404-only or automatic rule, asks for none; importing 1,000 rules asks for one.
 *
 * Observed through Seo's `@api`: RebuildRequesterInterface is given a recording implementation
 * (Fixture\RebuildRequestSpy). Rules are committed, so the commit callbacks dispatch the change
 * event as they do for a merchant.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac32RebuildRequestsTest extends SeoTestCase
{
    private const IMPORT_COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source',
    ];

    /**
     * @var RebuildRequestSpy|null
     */
    private ?RebuildRequestSpy $spy = null;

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
        $this->spy = RebuildRequestSpy::install();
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
        $this->deleteManyRules();
        $this->spy = null;
        parent::tearDown();
    }

    /**
     * What a newly saved rule is, and how many rebuilds it asks for.
     *
     * @return array<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function savedRules(): array
    {
        return [
            'an always-apply rule'          => [[], 1],
            'a 404-only rule'               => [['not_found_only' => true], 0],
            'an automatic rule'             => [['source' => 'auto', 'not_found_only' => true], 0],
            'an inactive always-apply rule' => [['is_active' => false], 0],
        ];
    }

    /**
     * @dataProvider savedRules
     * @param array<string, mixed> $data
     * @param int $expected
     * @return void
     */
    #[DataProvider('savedRules')]
    public function testSavingARule(array $data, int $expected): void
    {
        $this->spy?->forget();

        $this->rule($data + ['request_path' => $this->prefix . 'a', 'target_path' => $this->prefix . 'b']);

        $this->assertRequests($expected);
    }

    /**
     * @dataProvider savedRules
     * @param array<string, mixed> $data
     * @param int $expected
     * @return void
     */
    #[DataProvider('savedRules')]
    public function testDeletingARule(array $data, int $expected): void
    {
        $rule = $this->rule($data + ['request_path' => $this->prefix . 'a', 'target_path' => $this->prefix . 'b']);
        $this->spy?->forget();

        $this->rules()->deleteById((int) $rule->getRedirectId());

        $this->assertRequests($expected);
    }

    /**
     * Changes to a stored rule: the starting rule, the change, and how many rebuilds it asks for.
     * The path is given without the test's prefix.
     *
     * @return array<string, array{0: array<string, mixed>, 1: callable, 2: int}>
     */
    public static function changes(): array
    {
        $always = ['request_path' => 'a', 'target_path' => 'b'];
        $only   = $always + ['not_found_only' => true];

        $off    = $always + ['is_active' => false];

        return [
            'path changed'             => [$always, 'path', 1],
            'store views changed'      => [$always, 'stores', 1],
            'deactivated'              => [$always, 'deactivate', 1],
            'activated'                => [$off, 'activate', 1],
            'moved to 404-only'        => [$always, 'to-404-only', 1],
            'moved to always-apply'    => [$only, 'to-always', 1],
            'target changed only'      => [$always, 'target', 0],
            'status code changed only' => [$always, 'status', 0],
            'comment changed only'     => [$always, 'comment', 0],
            '404-only: path changed'   => [$only, 'path', 0],
            '404-only: store views'    => [$only, 'stores', 0],
            '404-only: deactivated'    => [$only, 'deactivate', 0],
            '404-only: activated'      => [$only + ['is_active' => false], 'activate', 0],
            '404-only: target changed' => [$only, 'target', 0],
        ];
    }

    /**
     * @dataProvider changes
     * @param array<string, mixed> $start
     * @param string $change What is changed: path, stores, deactivate, activate, to-404-only, to-always,
     *                       target, status or comment
     * @param int $expected
     * @return void
     */
    #[DataProvider('changes')]
    public function testChangingARule(array $start, string $change, int $expected): void
    {
        $start['request_path'] = $this->prefix . $start['request_path'];
        $start['target_path']  = $this->prefix . $start['target_path'];
        $rule                  = $this->rule($start);
        $this->spy?->forget();

        match ($change) {
            'path'        => $rule->setRequestPath($this->prefix . 'c'),
            'stores'      => $rule->setStoreIds([1]),
            'deactivate'  => $rule->setIsActive(false),
            'activate'    => $rule->setIsActive(true),
            'to-404-only' => $rule->setNotFoundOnly(true),
            'to-always'   => $rule->setNotFoundOnly(false),
            'target'      => $rule->setTargetPath($this->prefix . 'other'),
            'status'      => $rule->setRedirectType(302),
            'comment'     => $rule->setComment('why'),
        };
        $this->rules()->save($rule);

        $this->assertRequests($expected);
    }

    /**
     * An import is one change, however many rules it writes: 1,000 rules, one rebuild.
     *
     * @group mageos-redirect-seo-import
     * @return void
     */
    #[Group('mageos-redirect-seo-import')]
    public function testImportingAThousandAlwaysApplyRulesAsksForOneRebuild(): void
    {
        $this->spy?->forget();

        $result = $this->runImport(1000, '0');

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $this->assertCount(1000, $this->rulesUnder($this->prefix), 'All 1,000 rules were imported.');
        $this->assertRequests(1);
    }

    /**
     * A thousand 404-only rules change nothing a sitemap lists.
     *
     * @group mageos-redirect-seo-import
     * @return void
     */
    #[Group('mageos-redirect-seo-import')]
    public function testImportingNotFoundOnlyRulesAsksForNoRebuild(): void
    {
        $this->spy?->forget();

        $result = $this->runImport(20, '1');

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $this->assertCount(20, $this->rulesUnder($this->prefix));
        $this->assertRequests(0);
    }

    /**
     * Assert the number of rebuilds asked for since the spy was last cleared, all of them ALL_TYPES.
     *
     * @param int $count
     * @return void
     */
    private function assertRequests(int $count): void
    {
        $this->assertSame(
            array_fill(0, $count, RebuildRequesterInterface::ALL_TYPES),
            $this->spy?->requests(),
            \sprintf('Expected %d ALL_TYPES rebuild request(s).', $count)
        );
    }

    /**
     * Validate and import a CSV of rules for all store views, as the admin's two steps do.
     *
     * @param int $rows
     * @param string $notFoundOnly `0` or `1`
     * @return array{valid: bool, imported: bool, errors: array<string, int[]>}
     */
    private function runImport(int $rows, string $notFoundOnly): array
    {
        $quote = static fn (string $cell): string => '"' . str_replace('"', '""', $cell) . '"';
        $lines = [implode(',', array_map($quote, self::IMPORT_COLUMNS))];
        for ($n = 1; $n <= $rows; $n++) {
            $lines[] = implode(',', array_map($quote, [
                $this->prefix . 'import/' . $n, $this->prefix . 'new/' . $n, '301', 'all', $notFoundOnly, '1', '',
                '', 'manual',
            ]));
        }
        $file = 'mageos_redirect_ac32/' . uniqid() . '.csv';
        $this->varDirectory()->writeFile($file, implode("\n", $lines) . "\n");
        $this->files[] = $file;

        $objectManager = Bootstrap::getObjectManager();
        $import        = $objectManager->create(Import::class);
        $import->setData([
            'entity'                               => 'mageos_redirect',
            'behavior'                             => Import::BEHAVIOR_APPEND,
            Import::FIELD_NAME_VALIDATION_STRATEGY
                => ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR,
            Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
            Import::FIELD_FIELD_SEPARATOR          => ',',
        ]);
        $source = $objectManager->create(Csv::class, ['file' => $file, 'directory' => $this->varDirectory()]);

        $valid    = $import->validateSource($source);
        $imported = $valid && $import->importSource();

        return [
            'valid'    => $valid,
            'imported' => $imported,
            'errors'   => $import->getErrorAggregator()->getRowsGroupedByErrorCode(),
        ];
    }

    /**
     * Delete the imported rules in one bulk change, so a thousand deletes are one event.
     *
     * @return void
     */
    private function deleteManyRules(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $buffer        = $objectManager->get(ChangeBuffer::class);
        $buffer->collect(function (): void {
            for ($round = 0; $round < 5; $round++) {
                $rules = $this->rulesUnder((string) $this->prefix);
                if ($rules === []) {
                    return;
                }
                foreach ($rules as $rule) {
                    $this->rules()->deleteById((int) $rule->getRedirectId());
                }
            }
        });
    }

    /**
     * @return WriteInterface
     */
    private function varDirectory(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_DIR);
    }
}

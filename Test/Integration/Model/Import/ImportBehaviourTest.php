<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Import;

use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureBeforeTransaction;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use PHPUnit\Framework\TestCase;

/**
 * The three import behaviours, whole-file refusal and target resolution, through core's Import model
 * against the real database (docs/import-export.md defines each in prose).
 *
 * Database isolation is on: Replace deletes every rule of the file's sources that the file doesn't
 * list, which must roll back with the test. The change events fire at a real commit, so they are
 * tested in ImportChangeEventTest instead.
 *
 * The second store view is created with DataFixtureBeforeTransaction: creating a store view runs DDL,
 * which MySQL refuses inside the test's transaction. The fixture commits before the transaction opens
 * and is reverted after it, so isolation stays on for everything the test imports, Replace included.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ImportBehaviourTest extends TestCase
{
    use RunsImports;

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->startRunning();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->finishRunning();
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testAddUpdateCreatesRulesWithTheColumnDefaults(): void
    {
        $result = $this->runImport(
            ['request_path', 'target', 'store_view_code'],
            [
                ['request_path' => $this->prefix . 'a', 'target' => 'x', 'store_view_code' => 'all'],
                [
                    'request_path'    => $this->prefix . 'w/*',
                    'target'          => 'y/$1',
                    'store_view_code' => $this->defaultStoreCode(),
                ],
            ],
            Import::BEHAVIOR_APPEND
        );

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $rule = $this->ruleAt('a');
        $this->assertSame(301, $rule->getRedirectType());
        $this->assertTrue($rule->getIsActive());
        $this->assertFalse($rule->getNotFoundOnly());
        $this->assertNull($rule->getExpiresAt());
        $this->assertSame([0], $rule->getStoreIds());
        $this->assertSame([$this->defaultStoreId()], $this->ruleAt('w/*')->getStoreIds());
        $this->assertSame(2, $result['import']->getCreatedItemsCount());
    }

    /**
     * @return void
     */
    public function testAddUpdateUpdatesTheRuleWithTheSamePathStoreViewsAndSourceInPlace(): void
    {
        $stored = $this->saveRule('a', ['target_path' => 'old-target']);
        $same   = $this->saveRule('same', ['target_path' => 'unchanged']);

        $result = $this->runImport(self::COLUMNS, [
            $this->row('a', ['target' => 'new-target', 'redirect_type' => '302', 'comment' => 'edited']),
            $this->row('same', ['target' => 'unchanged']),
            $this->row('b'),
        ], Import::BEHAVIOR_APPEND);

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $updated = $this->ruleAt('a');
        $this->assertSame((int) $stored->getRedirectId(), (int) $updated->getRedirectId(), 'Updated, not re-created.');
        $this->assertSame('new-target', $updated->getTargetPath());
        $this->assertSame(302, $updated->getRedirectType());
        $this->assertSame('edited', $updated->getComment());
        $this->assertSame((int) $same->getRedirectId(), (int) $this->ruleAt('same')->getRedirectId());
        $this->assertSame(1, $result['import']->getCreatedItemsCount());
        $this->assertSame(1, $result['import']->getUpdatedItemsCount(), 'The unchanged row is not counted.');
        $this->assertCount(3, $this->rulesUnder());
    }

    /**
     * @return void
     */
    public function testARuleOfAnotherSourceIsADifferentRule(): void
    {
        $this->saveRule('a', ['source' => 'auto', 'not_found_only' => true]);

        $result = $this->runImport(self::COLUMNS, [$this->row('a')], Import::BEHAVIOR_APPEND);

        $this->assertTrue($result['imported']);
        $this->assertCount(2, $this->rulesUnder());
    }

    /**
     * @return void
     */
    #[DataFixtureBeforeTransaction(StoreFixture::class, as: 'store_b')]
    public function testAddUpdateRefusesARowThatSharesAStoreViewWithADifferentRuleAndWritesNothing(): void
    {
        $storeB = DataFixtureStorageManager::getStorage()->get('store_b');
        $stored = $this->saveRule('a', ['store_ids' => [$this->defaultStoreId(), (int) $storeB->getId()]]);

        $result = $this->runImport(self::COLUMNS, [
            $this->row('fresh'),
            $this->row('a', ['store_view_code' => $this->defaultStoreCode(), 'target' => 'other']),
        ], Import::BEHAVIOR_APPEND);

        $this->assertFalse($result['valid']);
        $this->assertFalse($result['imported']);
        $message = (string) array_key_first(array_filter(
            $result['errors'],
            static fn (array $rows): bool => $rows === [2]
        ));
        $this->assertStringContainsString('rule ' . $stored->getRedirectId(), $message);
        $this->assertCount(1, $this->rulesUnder(), 'The valid row beside the conflict was not written.');
    }

    /**
     * @return void
     */
    public function testTwoRowsForTheSamePathAndStoreViewRefuseTheFile(): void
    {
        $result = $this->runImport(self::COLUMNS, [$this->row('a'), $this->row('A')], Import::BEHAVIOR_APPEND);

        $this->assertFalse($result['valid']);
        $this->assertSame([2], array_values($result['errors'])[0]);
        $this->assertSame([], $this->rulesUnder());
    }

    /**
     * Any one bad row refuses the file even when the admin chose to skip errors: a half-applied set of
     * redirects is worse than none.
     *
     * @return void
     */
    public function testSkipErrorsDoesNotLetTheValidRowsThrough(): void
    {
        $result = $this->runImport(
            self::COLUMNS,
            [$this->row('good'), $this->row('bad', ['redirect_type' => '999'])],
            Import::BEHAVIOR_APPEND,
            ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_SKIP_ERRORS
        );

        $this->assertFalse($result['valid']);
        $this->assertFalse($result['imported']);
        $this->assertSame([], $this->rulesUnder());
    }

    /**
     * @return void
     */
    public function testEveryProblemIsReportedWithItsRowNumber(): void
    {
        $result = $this->runImport(self::COLUMNS, [
            $this->row('ok'),
            $this->row('bad-type', ['redirect_type' => '999']),
            $this->row('bad-store', ['store_view_code' => 'no_such_store']),
            $this->row('past', ['expires_at' => '2000-01-01 00:00:00']),
        ], Import::BEHAVIOR_APPEND);

        $this->assertFalse($result['valid']);
        $byRow = [];
        foreach ($result['errors'] as $message => $rows) {
            foreach ($rows as $row) {
                $byRow[$row][] = $message;
            }
        }
        $this->assertSame([2, 3, 4], array_keys($byRow));
        $this->assertStringContainsString('"redirect_type" 999', $byRow[2][0]);
        $this->assertStringContainsString('"no_such_store"', $byRow[3][0]);
        $this->assertStringContainsString('not in the future', $byRow[4][0]);
    }

    /**
     * @return void
     */
    public function testReplaceMakesTheStoredRulesOfTheFilesSourcesExactlyTheFile(): void
    {
        $kept      = $this->saveRule('kept', ['target_path' => 'old']);
        $this->saveRule('omitted');
        $automatic = $this->saveRule('auto-omitted', ['source' => 'auto', 'not_found_only' => true]);

        $result = $this->runImport(self::COLUMNS, [
            $this->row('kept', ['target' => 'replaced']),
            $this->row('added'),
        ], Import::BEHAVIOR_REPLACE);

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $rules = array_keys($this->rulesUnder());
        $this->assertSame(
            [$this->prefix . 'added|manual', $this->prefix . 'auto-omitted|auto', $this->prefix . 'kept|manual'],
            $rules,
            'The omitted manual rule is gone; the automatic one is outside the file\'s sources.'
        );
        $this->assertSame((int) $kept->getRedirectId(), (int) $this->ruleAt('kept')->getRedirectId());
        $this->assertSame('replaced', $this->ruleAt('kept')->getTargetPath());
        $this->assertSame(
            (int) $automatic->getRedirectId(),
            (int) $this->ruleAt('auto-omitted', 'auto')->getRedirectId()
        );
        $this->assertSame(1, $result['import']->getDeletedItemsCount());
    }

    /**
     * @return void
     */
    #[DataFixtureBeforeTransaction(StoreFixture::class, as: 'store_b')]
    public function testReplaceReplacesARuleWhoseStoreViewsDifferInsteadOfRefusingIt(): void
    {
        $storeB = DataFixtureStorageManager::getStorage()->get('store_b');
        $stored = $this->saveRule('a', ['store_ids' => [$this->defaultStoreId(), (int) $storeB->getId()]]);

        $result = $this->runImport(
            self::COLUMNS,
            [$this->row('a', ['store_view_code' => $this->defaultStoreCode()])],
            Import::BEHAVIOR_REPLACE
        );

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $rule = $this->ruleAt('a');
        $this->assertNotSame((int) $stored->getRedirectId(), (int) $rule->getRedirectId());
        $this->assertSame([$this->defaultStoreId()], $rule->getStoreIds());
    }

    /**
     * @return void
     */
    public function testDeleteRemovesTheRuleEachRowIdentifiesAndReadsOnlyThreeColumns(): void
    {
        $this->saveRule('a');
        $this->saveRule('keep');

        $result = $this->runImport(
            ['request_path', 'store_view_code', 'redirect_type'],
            [['request_path' => $this->prefix . 'a', 'store_view_code' => 'all', 'redirect_type' => 'ignored']],
            Import::BEHAVIOR_DELETE
        );

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $this->assertSame([$this->prefix . 'keep|manual'], array_keys($this->rulesUnder()));
        $this->assertSame(1, $result['import']->getDeletedItemsCount());
    }

    /**
     * @return void
     */
    public function testDeleteRefusesARowThatMatchesNoRule(): void
    {
        $this->saveRule('a');

        $result = $this->runImport(
            ['request_path', 'store_view_code'],
            [
                ['request_path' => $this->prefix . 'a', 'store_view_code' => 'all'],
                ['request_path' => $this->prefix . 'nothing', 'store_view_code' => 'all'],
            ],
            Import::BEHAVIOR_DELETE
        );

        $this->assertFalse($result['valid']);
        $this->assertSame([2], array_values($result['errors'])[0]);
        $this->assertCount(1, $this->rulesUnder(), 'The matching row deleted nothing either.');
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    #[DataFixture(CategoryFixture::class, as: 'category')]
    public function testTargetsAreResolvedByTheirOwnKey(): void
    {
        $storage  = DataFixtureStorageManager::getStorage();
        $product  = $storage->get('product');
        $category = $storage->get('category');
        $page     = $this->cmsPage($this->prefix . 'page');

        $result = $this->runImport(self::COLUMNS, [
            $this->row('p', ['target' => 'product:' . $product->getSku()]),
            $this->row('c', ['target' => 'category:' . $category->getId()]),
            $this->row('s', ['target' => 'cms_page:' . $page->getIdentifier()]),
        ], Import::BEHAVIOR_APPEND);

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $this->assertSame(['product', (int) $product->getId(), null], $this->targetOf('p'));
        $this->assertSame(['category', (int) $category->getId(), null], $this->targetOf('c'));
        $this->assertSame(['cms_page', (int) $page->getId(), null], $this->targetOf('s'));
    }

    /**
     * @return void
     */
    public function testAReferenceThatDoesNotResolveRefusesTheFile(): void
    {
        $result = $this->runImport(self::COLUMNS, [
            $this->row('p', ['target' => 'product:NO-SUCH-SKU-' . uniqid()]),
            $this->row('c', ['target' => 'category:99999999']),
            $this->row('s', ['target' => 'cms_page:no-such-page-' . uniqid()]),
        ], Import::BEHAVIOR_APPEND);

        $this->assertFalse($result['valid']);
        $this->assertSame([], $this->rulesUnder());
        $rows = array_merge(...array_values($result['errors']));
        sort($rows);
        $this->assertSame([1, 2, 3], $rows);
    }

    /**
     * A page identifier that is a different page in two store views is ambiguous for a row that covers
     * both, and fine for a row that covers one.
     *
     * @return void
     */
    #[DataFixtureBeforeTransaction(StoreFixture::class, as: 'store_b')]
    public function testACmsIdentifierThatMeansTwoPagesIsAmbiguousForAllStoreViews(): void
    {
        $storeB = DataFixtureStorageManager::getStorage()->get('store_b');
        $first  = $this->cmsPage($this->prefix . 'shared', [$this->defaultStoreId()]);
        $this->cmsPage($this->prefix . 'shared', [(int) $storeB->getId()]);

        $result = $this->runImport(self::COLUMNS, [
            $this->row('ambiguous', ['target' => 'cms_page:' . $this->prefix . 'shared']),
            $this->row('single', [
                'target'          => 'cms_page:' . $this->prefix . 'shared',
                'store_view_code' => $this->defaultStoreCode(),
            ]),
        ], Import::BEHAVIOR_APPEND);

        $this->assertFalse($result['valid']);
        $this->assertSame([1], array_values($result['errors'])[0], 'Only the all-store-views row is ambiguous.');
        $this->assertStringContainsString('ambiguous', (string) array_key_first($result['errors']));

        $retry = $this->runImport(self::COLUMNS, [$this->row('single', [
            'target'          => 'cms_page:' . $this->prefix . 'shared',
            'store_view_code' => $this->defaultStoreCode(),
        ])], Import::BEHAVIOR_APPEND);
        $this->assertTrue($retry['imported']);
        $this->assertSame(['cms_page', (int) $first->getId(), null], $this->targetOf('single'));
    }

    /**
     * @param string $path
     * @return array{0: string, 1: int|null, 2: string|null}
     */
    private function targetOf(string $path): array
    {
        $rule = $this->ruleAt($path);

        return [$rule->getTargetType(), $rule->getTargetEntityId(), $rule->getTargetPath()];
    }
}

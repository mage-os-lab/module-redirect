<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\ImportExport\Helper\Data as DataHelper;
use Magento\ImportExport\Model\Import\AbstractSource;
use Magento\ImportExport\Model\Import as ImportModel;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\ResourceModel\Helper as ResourceHelper;
use Magento\ImportExport\Model\ResourceModel\Import\Data as ImportData;
use MageOS\Redirect\Model\Import\CategoryPaths;
use MageOS\Redirect\Model\Import\Plan;
use MageOS\Redirect\Model\Import\Planner;
use MageOS\Redirect\Model\Import\Redirect;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RowParser;
use MageOS\Redirect\Model\Import\RuleWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The core-facing entity: that a file is read and planned whole, that any problem refuses the whole of
 * it (nothing staged, validation strategy forced to stop-on-error), and that the import step plans
 * again before it writes.
 *
 * Core's error aggregator, source and data table are doubled; RowParser, Planner and RuleWriter have
 * their own tests.
 */
class RedirectTest extends TestCase
{
    private const HEADER = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active',
        'expires_at', 'comment', 'source',
    ];

    /**
     * Errors the aggregator received: [code, row number, message].
     *
     * @var array<int, array{0: string, 1: int|null, 2: string|null}>
     */
    private array $errors = [];

    /**
     * Calls to initValidationStrategy().
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private array $strategies = [];

    /**
     * The category paths the entity is built with; a stub when a test doesn't set one.
     *
     * @var CategoryPaths|null
     */
    private ?CategoryPaths $categoryPaths = null;

    /**
     * The column argument of each error the aggregator received (the missing column names).
     *
     * @var array<int, mixed>
     */
    private array $columns = [];

    /**
     * The message templates the entity registered with the aggregator, by error code.
     *
     * @var array<string, string>
     */
    private array $templates = [];

    /**
     * The row sets the doubled data table staged (one per saveBunch).
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    private array $staged = [];

    /**
     * What the doubled planner was asked to plan.
     *
     * @var Row[][]
     */
    private array $planned = [];

    protected function setUp(): void
    {
        // Core's staging code reads a JSON serializer from the object manager (it has no constructor
        // argument for it); a unit test has none, so hand it that one service.
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn(new Json());
        ObjectManager::setInstance($objectManager);

        $this->errors     = [];
        $this->columns    = [];
        $this->templates  = [];
        $this->strategies = [];
        $this->staged     = [];
        $this->planned    = [];
    }

    protected function tearDown(): void
    {
        $this->categoryPaths = null;
        (new \ReflectionProperty(ObjectManager::class, '_instance'))->setValue(null, null);
    }

    public function testAFileWithoutProblemsIsStagedAndPlannedWhole(): void
    {
        $entity = $this->entity();
        $entity->setSource($this->source([['old', 'new', '', 'all'], ['older', 'newer', '', 'all']]));

        $entity->validateData();

        $this->assertSame([], $this->errors);
        $this->assertCount(1, $this->staged);
        $this->assertSame([0, 1], array_keys($this->staged[0]));
        $this->assertSame([0, 1], array_keys($this->planned[0]));
        $this->assertSame([], $this->strategies);
    }

    public function testOneBadRowRefusesTheWholeFileAndStagesNothing(): void
    {
        $entity = $this->entity();
        $entity->setSource($this->source([
            ['old', 'new', '', 'all'],
            ['BAD', 'x', '', 'all'],
            ['older', 'newer', '', 'all'],
        ]));

        $entity->validateData();

        $this->assertSame([[1, 'row 2 is bad']], $this->rowErrors());
        $this->assertSame([], $this->staged, 'The valid rows must not be staged for a later import.');
        $this->assertSame(
            [[ProcessingErrorAggregatorInterface::VALIDATION_STRATEGY_STOP_ON_ERROR, 0]],
            $this->strategies,
            'Whatever the admin chose, no error is allowed.'
        );
        $this->assertSame(3, $entity->getProcessedRowsCount());
    }

    public function testAProblemOnlyTheWholeFileShowsIsReportedWithItsRow(): void
    {
        $entity = $this->entity(new Plan([1 => [__('Row 2 repeats row 1.')]]));
        $entity->setSource($this->source([['old', 'new', '', 'all'], ['old', 'new', '', 'all']]));

        $entity->validateData();

        $this->assertSame([[1, 'Row 2 repeats row 1.']], $this->rowErrors());
        $this->assertSame([], $this->staged);
    }

    public function testEveryProblemOfARowIsKeptEvenWhenTheyShareAnErrorCode(): void
    {
        $parser = $this->createStub(RowParser::class);
        $parser->method('parse')->willReturn(new Row(0, 'x', 'x', [1], 'manual', errors: [__('first'), __('second')]));
        $entity = $this->entity(null, $parser);
        $entity->setSource($this->source([['x', 'y', '', 'all']]));

        $entity->validateData();

        $this->assertSame([[0, 'first'], [0, 'second']], $this->rowErrors());
    }

    public function testAMissingColumnIsReportedBeforeAnyRowIsRead(): void
    {
        $entity = $this->entity();
        $entity->setSource(new class (['request_path', 'store_view_code'], [['old', 'all']]) extends AbstractSource {
            /**
             * @param string[] $columns
             * @param array<int, string[]> $rows
             */
            public function __construct(array $columns, private readonly array $rows)
            {
                parent::__construct($columns);
            }

            /**
             * @return string[]|false
             */
            protected function _getNextRow()
            {
                return $this->rows[$this->_key] ?? false;
            }
        });

        $entity->validateData();

        $this->assertNotEmpty($this->errors);
        $this->assertSame('columnNotFound', $this->errors[0][0]);
        $this->assertSame([], $this->planned);
    }

    public function testDeleteNeedsNoTargetColumn(): void
    {
        $entity = $this->entity();
        $entity->setParameters(['behavior' => ImportModel::BEHAVIOR_DELETE]);
        $entity->setSource(new class (['request_path', 'store_view_code'], [['old', 'all']]) extends AbstractSource {
            /**
             * @param string[] $columns
             * @param array<int, string[]> $rows
             */
            public function __construct(array $columns, private readonly array $rows)
            {
                parent::__construct($columns);
            }

            /**
             * @return string[]|false
             */
            protected function _getNextRow()
            {
                return $this->rows[$this->_key] ?? false;
            }
        });

        $entity->validateData();

        $this->assertSame([], $this->errors);
    }

    public function testTheImportStepPlansTheStagedRowsAgainAndWritesThePlan(): void
    {
        $plan   = new Plan([], [], [], [new Row(0, 'old', 'old', [1], 'manual')]);
        $writer = $this->createMock(RuleWriter::class);
        $writer->expects($this->once())->method('write')->with($plan)->willReturn(
            ['created' => 2, 'updated' => 3, 'deleted' => 1, 'unchanged' => 4]
        );
        $staged = [[0 => ['request_path' => 'old'], 1 => ['request_path' => 'older']]];
        $entity = $this->entity($plan, null, $writer, $staged);

        $this->assertTrue($entity->importData());

        $this->assertSame(2, $entity->getCreatedItemsCount());
        $this->assertSame(3, $entity->getUpdatedItemsCount());
        $this->assertSame(1, $entity->getDeletedItemsCount());
        $this->assertSame([0, 1], array_keys($this->planned[0]));
    }

    /**
     * @dataProvider refusedRoles
     * @param string $behavior
     * @param string[] $granted
     * @param string $says
     */
    #[DataProvider('refusedRoles')]
    public function testAnAdminRoleWithoutTheGrantsIsRefusedAndNothingIsStagedOrWritten(
        string $behavior,
        array $granted,
        string $says
    ): void {
        $writer = $this->createMock(RuleWriter::class);
        $writer->expects($this->never())->method('write');
        $entity = $this->entity(null, null, $writer, [[0 => ['request_path' => 'old']]], '3', $granted);
        $entity->setParameters(['behavior' => $behavior]);
        $entity->setSource($this->source([['old', 'new', '', 'all']]));

        try {
            $entity->validateData();
            $this->fail('The validation went ahead.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
        }
        $this->assertSame([], $this->staged);
        $this->assertSame([], $this->planned);

        // The step a forged "start import" request would reach is refused the same way.
        try {
            $entity->importData();
            $this->fail('The import went ahead.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string[], 2: string}>
     */
    public static function refusedRoles(): array
    {
        return [
            'add/update, no save'   => [ImportModel::BEHAVIOR_APPEND, [], 'Save Redirects'],
            'replace, only save'    => [
                ImportModel::BEHAVIOR_REPLACE,
                ['MageOS_Redirect::redirect_save'],
                'Delete Redirects',
            ],
            'delete, only save'     => [
                ImportModel::BEHAVIOR_DELETE,
                ['MageOS_Redirect::redirect_save'],
                'Delete Redirects',
            ],
            'delete, only delete'   => [
                ImportModel::BEHAVIOR_DELETE,
                ['MageOS_Redirect::redirect_delete'],
                'Save Redirects',
            ],
        ];
    }

    public function testAnAdminRoleWithTheGrantsMayImportAndAddUpdateNeedsNoDeleteGrant(): void
    {
        $entity = $this->entity(null, null, null, [], '3', ['MageOS_Redirect::redirect_save']);
        $entity->setSource($this->source([['old', 'new', '', 'all']]));

        $entity->validateData();

        $this->assertSame([], $this->errors);
        $this->assertCount(1, $this->staged);

        $full = $this->entity(
            null,
            null,
            null,
            [],
            '3',
            ['MageOS_Redirect::redirect_save', 'MageOS_Redirect::redirect_delete']
        );
        $full->setParameters(['behavior' => ImportModel::BEHAVIOR_REPLACE]);
        $full->setSource($this->source([['old', 'new', '', 'all']]));
        $full->validateData();
        $this->assertSame([], $this->errors);
    }

    public function testOutsideAnAdminSessionNothingIsChecked(): void
    {
        $entity = $this->entity();
        $entity->setParameters(['behavior' => ImportModel::BEHAVIOR_DELETE]);
        $entity->setSource($this->source([['old', 'new', '', 'all']]));

        $entity->validateData();

        $this->assertSame([], $this->errors);
    }

    public function testEachCheckAndEachWriteStepStartsFromAFreshReadOfTheCategoryTree(): void
    {
        $this->categoryPaths = $this->createMock(CategoryPaths::class);
        // A reset at the start of each of the two checks, and at the start and the end of each write step.
        $this->categoryPaths->expects($this->exactly(6))->method('_resetState');

        // Two checks of two files, then two write steps, as a worker handling jobs one after another.
        foreach ([['old', 'new', '', 'all'], ['older', 'newer', '', 'all']] as $row) {
            $entity = $this->entity();
            $entity->setSource($this->source([$row]));
            $entity->validateData();
        }
        $writer = $this->createStub(RuleWriter::class);
        $writer->method('write')->willReturn(['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 1]);
        foreach ([0, 1] as $run) {
            $this->assertTrue(
                $this->entity(null, null, $writer, [[0 => ['request_path' => 'old']]])->importData(),
                'Write step ' . $run
            );
        }
    }

    public function testTheImportStepWritesNothingWhenTheFileNoLongerPasses(): void
    {
        $writer = $this->createMock(RuleWriter::class);
        $writer->expects($this->never())->method('write');
        $entity = $this->entity(
            new Plan([0 => [__('Another rule already uses it.')]]),
            null,
            $writer,
            [[0 => ['request_path' => 'old']]]
        );

        try {
            $entity->importData();
            $this->fail('The import went ahead.');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('Nothing was imported', $e->getMessage());
            $this->assertStringContainsString('Row 1: Another rule already uses it.', $e->getMessage());
        }
    }

    public function testTheImportStepRefusesStagedRowsThatNoLongerParse(): void
    {
        $writer = $this->createMock(RuleWriter::class);
        $writer->expects($this->never())->method('write');
        $entity = $this->entity(null, null, $writer, [[2 => ['request_path' => 'BAD']]]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Row 3: row 3 is bad');

        $entity->importData();
    }

    public function testTheCoreErrorTemplatesAreRegisteredWithTheAggregator(): void
    {
        $this->entity();

        $this->assertSame('We can\'t find required columns: %s.', $this->templates['columnNotFound'] ?? null);
        $this->assertGreaterThanOrEqual(5, \count($this->templates));
    }

    public function testAnUnknownColumnInTheHeaderIsReported(): void
    {
        $entity = $this->entity();
        $header = array_merge(self::HEADER, ['bogus_column']);
        $entity->setSource(new class ($header, [['old', 'new']]) extends AbstractSource {
            /**
             * @param string[] $columns
             * @param array<int, string[]> $rows
             */
            public function __construct(array $columns, private readonly array $rows)
            {
                parent::__construct($columns);
            }

            /**
             * @return string[]|false
             */
            protected function _getNextRow()
            {
                return $this->rows[$this->_key] ?? false;
            }
        });

        $entity->validateData();

        $this->assertSame('invalidAttributeName', $this->errors[0][0] ?? null);
        $this->assertSame([], $this->planned);
    }

    /**
     * @dataProvider requiredColumns
     * @param string $behavior
     * @param string[] $header
     * @param string $missing
     */
    #[DataProvider('requiredColumns')]
    public function testEachRequiredColumnOfABehaviourIsChecked(string $behavior, array $header, string $missing): void
    {
        $entity = $this->entity();
        $entity->setParameters(['behavior' => $behavior]);
        $entity->setSource(new class ($header, []) extends AbstractSource {
            /**
             * @param string[] $columns
             * @param array<int, string[]> $rows
             */
            public function __construct(array $columns, private readonly array $rows)
            {
                parent::__construct($columns);
            }

            /**
             * @return string[]|false
             */
            protected function _getNextRow()
            {
                return $this->rows[$this->_key] ?? false;
            }
        });

        $entity->validateData();

        $this->assertSame(['columnNotFound'], array_column($this->errors, 0));
        $this->assertSame([$missing], $this->columns);
    }

    /**
     * @return array<string, array{0: string, 1: string[], 2: string}>
     */
    public static function requiredColumns(): array
    {
        return [
            'add/update, no path'   => [ImportModel::BEHAVIOR_APPEND, ['target', 'store_view_code'], 'request_path'],
            'add/update, no target' => [ImportModel::BEHAVIOR_APPEND, ['request_path', 'store_view_code'], 'target'],
            'add/update, no stores' => [ImportModel::BEHAVIOR_APPEND, ['request_path', 'target'], 'store_view_code'],
            'delete, no path'       => [ImportModel::BEHAVIOR_DELETE, ['store_view_code'], 'request_path'],
            'delete, no stores'     => [ImportModel::BEHAVIOR_DELETE, ['request_path'], 'store_view_code'],
        ];
    }

    public function testARowPositionGivenAsAStringIsReadAsANumber(): void
    {
        $entity = $this->entity();

        // Core hands the position over as it came out of the source; a string reaches here from callers
        // that do not know it is typed.
        $validateRow = new \ReflectionMethod($entity, 'validateRow');
        $this->assertTrue($validateRow->invoke($entity, ['request_path' => 'old'], '2'));
        $this->assertFalse($validateRow->invoke($entity, ['request_path' => 'BAD'], '3'));
        $this->assertSame([[3, 'row 4 is bad']], $this->rowErrors());
    }

    public function testTheValidationStepReturnsItselfWhetherOrNotTheFileIsRefused(): void
    {
        $entity = $this->entity();
        $entity->setSource($this->source([['BAD', 'x', '', 'all']]));
        $step = new \ReflectionMethod($entity, '_saveValidatedBunches');

        $this->assertSame($entity, $step->invoke($entity));
    }

    public function testTheImportStepNamesAtMostTheFirstFiveProblemsInTheOrderTheyWereFound(): void
    {
        $bunch  = [];
        foreach ([0, 1, 2, 3, 4, 5] as $position) {
            $bunch[$position] = ['request_path' => 'BAD'];
        }
        $entity = $this->entity(null, null, null, [$bunch]);

        try {
            $entity->importData();
            $this->fail('The import went ahead.');
        } catch (LocalizedException $e) {
            $this->assertSame(
                'Nothing was imported. The file no longer passes the check, most likely because rules changed after'
                . ' it was checked. Check the file again. First problems: Row 1: row 1 is bad Row 2: row 2 is bad'
                . ' Row 3: row 3 is bad Row 4: row 4 is bad Row 5: row 5 is bad',
                $e->getMessage()
            );
        }
    }

    public function testTheImportStepAddsUpTheCountsOfEveryRun(): void
    {
        $writer = $this->createStub(RuleWriter::class);
        $writer->method('write')->willReturn(['created' => 2, 'updated' => 3, 'deleted' => 1, 'unchanged' => 0]);
        $entity = $this->entity(null, null, $writer, [[0 => ['request_path' => 'old']]]);

        $entity->importData();
        $entity->importData();

        $this->assertSame(4, $entity->getCreatedItemsCount());
        $this->assertSame(6, $entity->getUpdatedItemsCount());
        $this->assertSame(2, $entity->getDeletedItemsCount());
    }

    public function testTheRefusalsOfARoleAreWordedExactly(): void
    {
        $messages = [];
        $cases    = [
            [ImportModel::BEHAVIOR_APPEND, []],
            [ImportModel::BEHAVIOR_REPLACE, ['MageOS_Redirect::redirect_save']],
        ];
        foreach ($cases as [$behavior, $granted]) {
            $entity = $this->entity(null, null, null, [], '3', $granted);
            $entity->setParameters(['behavior' => $behavior]);
            $entity->setSource($this->source([['old', 'new', '', 'all']]));
            try {
                $entity->validateData();
                $this->fail('The validation went ahead.');
            } catch (LocalizedException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame(
            [
                'Your role may not import redirects. It needs "Save Redirects" under Marketing > SEO > Redirects'
                . ' in the role\'s resources. Nothing was imported.',
                'Your role may not use Replace or Delete here, because they delete redirects. It needs'
                . ' "Delete Redirects" under Marketing > SEO > Redirects in the role\'s resources.'
                . ' Nothing was imported.',
            ],
            $messages
        );
    }

    public function testTheEntityIsTheRedirectRulesEntityLoggedInImportHistory(): void
    {
        $entity = $this->entity();

        $this->assertSame('mageos_redirect', $entity->getEntityTypeCode());
        $this->assertTrue($entity->isNeedToLogInHistory());
    }

    /**
     * The row errors recorded, as [row number, message].
     *
     * @return array<int, array{0: int|null, 1: string|null}>
     */
    private function rowErrors(): array
    {
        return array_map(static fn (array $error): array => [$error[1], $error[2]], $this->errors);
    }

    /**
     * @param string[][] $rows Cells in HEADER order, up to the ones given
     * @return AbstractSource
     */
    private function source(array $rows): AbstractSource
    {
        $padded = array_map(
            static fn (array $cells): array => array_pad($cells, \count(self::HEADER), ''),
            $rows
        );

        return new class (self::HEADER, $padded) extends AbstractSource {
            /**
             * @param string[] $columns
             * @param array<int, string[]> $rows
             */
            public function __construct(array $columns, private readonly array $rows)
            {
                parent::__construct($columns);
            }

            /**
             * @return string[]|false
             */
            protected function _getNextRow()
            {
                return $this->rows[$this->_key] ?? false;
            }
        };
    }

    /**
     * @param Plan|null $plan What the doubled planner answers
     * @param RowParser|null $parser Default: a row whose path is BAD is invalid
     * @param RuleWriter|null $writer
     * @param array<int, array<int, string[]>> $bunches Staged bunches the data table hands the import step
     * @param string|null $roleId The admin role; null is no admin session (the CLI), where nothing is checked
     * @param string[] $granted The resources the role is granted
     * @return Redirect
     */
    private function entity(
        ?Plan $plan = null,
        ?RowParser $parser = null,
        ?RuleWriter $writer = null,
        array $bunches = [],
        ?string $roleId = null,
        array $granted = []
    ): Redirect {
        if ($parser === null) {
            $parser = $this->createStub(RowParser::class);
            $parser->method('parse')->willReturnCallback(
                static function (int $key, array $cells): Row {
                    $path = (string) ($cells['request_path'] ?? '');

                    return new Row(
                        $key,
                        $path,
                        $path,
                        [0],
                        'manual',
                        errors: $path === 'BAD' ? [__('row %1 is bad', $key + 1)] : []
                    );
                }
            );
        }

        $planner = $this->createStub(Planner::class);
        $planner->method('plan')->willReturnCallback(function (string $behavior, array $rows) use ($plan): Plan {
            $this->planned[] = $rows;

            return $plan ?? new Plan();
        });

        $data = $this->createStub(ImportData::class);
        $data->method('saveBunch')->willReturnCallback(function (string $entity, string $behavior, array $rows): int {
            $this->staged[] = $rows;

            return \count($this->staged);
        });
        $remaining = $bunches;
        $data->method('getNextUniqueBunch')->willReturnCallback(
            static function () use (&$remaining): ?array {
                return array_shift($remaining);
            }
        );

        $json = $this->createStub(JsonHelper::class);
        $json->method('jsonEncode')->willReturnCallback('json_encode');
        $resourceHelper = $this->createStub(ResourceHelper::class);
        $resourceHelper->method('getMaxDataSize')->willReturn(1048576);
        $dataHelper = $this->createStub(DataHelper::class);
        $dataHelper->method('getBunchSize')->willReturn(100);

        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => \in_array($resource, $granted, true)
        );
        $roleLocator = $this->createStub(RoleLocatorInterface::class);
        $roleLocator->method('getAclRoleId')->willReturn($roleId);

        return new Redirect(
            $json,
            $this->aggregator(),
            $resourceHelper,
            $dataHelper,
            $data,
            $parser,
            $planner,
            $writer ?? $this->createStub(RuleWriter::class),
            $authorization,
            $roleLocator,
            $this->categoryPaths ?? $this->createStub(CategoryPaths::class)
        );
    }

    /**
     * An aggregator that only counts what it is given.
     *
     * @return ProcessingErrorAggregatorInterface
     */
    private function aggregator(): ProcessingErrorAggregatorInterface
    {
        $aggregator = $this->createStub(ProcessingErrorAggregatorInterface::class);
        $aggregator->method('addError')->willReturnCallback(
            function (string $code, string $level, $row = null, $column = null, $message = null) use ($aggregator) {
                $this->errors[]  = [$code, $row, $message ?? $code];
                $this->columns[] = $column;

                return $aggregator;
            }
        );
        $aggregator->method('addErrorMessageTemplate')->willReturnCallback(
            function (string $code, string $template) use ($aggregator) {
                $this->templates[$code] = $template;

                return $aggregator;
            }
        );
        $aggregator->method('getErrorsCount')->willReturnCallback(fn (): int => \count($this->errors));
        $aggregator->method('initValidationStrategy')->willReturnCallback(
            function (string $strategy, int $allowed = 0) use ($aggregator) {
                $this->strategies[] = [$strategy, $allowed];

                return $aggregator;
            }
        );

        return $aggregator;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\ImportExport\Model\Import as ImportModel;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Import\FormulaGuard;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RowParser;
use MageOS\Redirect\Model\Import\RuleBuilder;
use MageOS\Redirect\Model\Import\StoreViewCodes;
use MageOS\Redirect\Model\Import\TargetReference;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Validator;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a CSV row means: defaults for empty cells, the file's own notations, every problem reported at
 * once under the file's column names, and for Delete only the cells that identify a rule.
 *
 * The real validator judges the rule (a row is checked by the same code as a rule saved in the admin);
 * the target lookups are doubled, their own test is TargetReferenceTest.
 */
class RowParserTest extends TestCase
{
    /**
     * "Now": 2026-11-06 12:00:00 UTC.
     */
    private const NOW = 1793966400;

    public function testEmptyOptionalCellsTakeTheFieldDefaults(): void
    {
        $row = $this->parse(['request_path' => '/old/', 'target' => 'new', 'store_view_code' => 'all']);

        $this->assertSame([], $row->errors);
        $this->assertSame('/old/', $row->requestPath);
        $this->assertSame('old', $row->normalisedPath);
        $this->assertSame([0], $row->storeIds);
        $this->assertSame('manual', $row->source);
        $this->assertSame(301, $row->redirectType);
        $this->assertFalse($row->notFoundOnly);
        $this->assertTrue($row->isActive);
        $this->assertNull($row->expiresAt);
        $this->assertNull($row->comment);
        $this->assertSame('new', $row->targetPath);
    }

    public function testEveryCellIsRead(): void
    {
        $row = $this->parse([
            'request_path'    => 'old/*',
            'target'          => 'new/$1',
            'redirect_type'   => '302',
            'store_view_code' => 'german, default',
            'not_found_only'  => 'YES',
            'is_active'       => 'no',
            'expires_at'      => '2030-01-01 00:00:00',
            'comment'         => ' =from the spreadsheet',
            'source'          => 'auto',
        ]);

        $this->assertSame([], $row->errors);
        $this->assertSame([1, 2], $row->storeIds);
        $this->assertSame(302, $row->redirectType);
        $this->assertTrue($row->notFoundOnly);
        $this->assertFalse($row->isActive);
        $this->assertSame('2030-01-01 00:00:00', $row->expiresAt);
        $this->assertSame('=from the spreadsheet', $row->comment, 'The export\'s formula space is taken off.');
        $this->assertSame('auto', $row->source);
    }

    /**
     * @dataProvider priorityCells
     * @param string $source
     * @param string $cell
     * @param int $expected
     */
    #[DataProvider('priorityCells')]
    public function testAnEmptyPriorityCellIsTheSourcesDefaultAndANumberIsKept(
        string $source,
        string $cell,
        int $expected
    ): void {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'new',
            'store_view_code' => 'all',
            'not_found_only'  => '1',
            'source'          => $source,
            'sort_order'      => $cell,
        ]);

        $this->assertSame([], $row->errors);
        $this->assertSame($expected, $row->sortOrder);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function priorityCells(): array
    {
        return [
            'manual, empty'     => ['manual', '', 0],
            'automatic, empty'  => ['auto', '', 10],
            'manual, a number'  => ['manual', '7', 7],
            'automatic, zero'   => ['auto', '0', 0],
            'padded'            => ['manual', ' 3 ', 3],
        ];
    }

    public function testAPriorityMissingFromTheFileIsTheDefault(): void
    {
        $row = $this->parse(['request_path' => 'old', 'target' => 'new', 'store_view_code' => 'all']);

        $this->assertSame(0, $row->sortOrder);
    }

    /**
     * @dataProvider badPriorityCells
     * @param string $cell
     */
    #[DataProvider('badPriorityCells')]
    public function testAPriorityThatIsNotAWholeNumberIsReportedUnderItsColumn(string $cell): void
    {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'new',
            'store_view_code' => 'all',
            'sort_order'      => $cell,
        ]);

        $this->assertSame(
            ['"sort_order" "' . $cell . '" is not a whole number. Use 0 or more; the lower number wins when two'
                . ' rules are equally specific.'],
            $this->messages($row)
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badPriorityCells(): array
    {
        return ['negative' => ['-1'], 'a word' => ['high'], 'a decimal' => ['1.5']];
    }

    public function testAMissingOrNullCellIsAnEmptyOne(): void
    {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'new',
            'store_view_code' => 'all',
            'comment'         => null,
        ]);

        $this->assertSame([], $row->errors);
        $this->assertNull($row->comment);
    }

    public function testAnEntityTargetCarriesItsTypeAndId(): void
    {
        $row = $this->parse(['request_path' => 'old', 'target' => 'product:ABC', 'store_view_code' => 'default']);

        $this->assertSame([], $row->errors);
        $this->assertSame('product', $row->targetType);
        $this->assertSame(42, $row->targetEntityId);
        $this->assertNull($row->targetPath);
    }

    public function testAGoneRuleNeedsNoTarget(): void
    {
        $row = $this->parse(['request_path' => 'old', 'redirect_type' => '410', 'store_view_code' => 'all']);

        $this->assertSame([], $row->errors);
    }

    public function testEveryProblemOfARowIsReportedTogether(): void
    {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'new',
            'redirect_type'   => 'permanent',
            'store_view_code' => 'france',
            'not_found_only'  => 'maybe',
            'expires_at'      => '2020-01-01 00:00:00',
            'source'          => 'robot',
        ]);

        $messages = $this->messages($row);
        $this->assertCount(5, $messages, implode("\n", $messages));
        $this->assertStringContainsString('"store_view_code" has "france"', $messages[0]);
        $this->assertStringContainsString('"redirect_type" "permanent" is not a number', $messages[1]);
        $this->assertStringContainsString('"not_found_only" "maybe" must be 1 or 0', $messages[2]);
        $this->assertStringContainsString('"source" "robot" is not one of', $messages[3]);
        $this->assertStringContainsString('"expires_at" is not in the future', $messages[4]);
    }

    public function testAnUnknownStoreViewIsNotAlsoReportedAsMissing(): void
    {
        $row = $this->parse(['request_path' => 'old', 'target' => 'new', 'store_view_code' => 'france']);

        $this->assertCount(1, $row->errors);
        $this->assertStringNotContainsString('store_ids', $this->messages($row)[0]);
    }

    public function testATargetThatDoesNotResolveIsReportedOnceUnderTheTargetColumn(): void
    {
        $row = $this->parse(['request_path' => 'old', 'target' => 'product:NOPE', 'store_view_code' => 'all']);

        $messages = $this->messages($row);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('no product has that SKU', $messages[0]);
    }

    public function testTheValidatorsFieldNamesBecomeTheFilesColumnNames(): void
    {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'javascript:alert(1)',
            'store_view_code' => 'all',
        ]);

        $messages = $this->messages($row);
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('"target" uses the "javascript:" scheme', $messages[0]);
        $this->assertStringNotContainsString('target_path', $messages[0]);
    }

    /**
     * @dataProvider missingRequiredCells
     * @param array<string, string> $cells
     * @param string $expected
     */
    #[DataProvider('missingRequiredCells')]
    public function testARowMissingWhatIdentifiesOrTargetsARuleIsRefused(array $cells, string $expected): void
    {
        $messages = $this->messages($this->parse($cells));

        $this->assertNotEmpty($messages);
        $this->assertStringContainsString($expected, $messages[0]);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function missingRequiredCells(): array
    {
        return [
            'no path'   => [['target' => 'new', 'store_view_code' => 'all'], '"request_path" is required'],
            'no target' => [['request_path' => 'old', 'store_view_code' => 'all'], '"target" is required'],
            'no stores' => [['request_path' => 'old', 'target' => 'new'], '"store_view_code" is required'],
        ];
    }

    public function testDeleteReadsOnlyThePathStoreViewsAndSource(): void
    {
        $row = $this->parse(
            [
                'request_path'    => '/old/',
                'store_view_code' => 'default',
                'redirect_type'   => 'nonsense',
                'target'          => 'product:NOPE',
            ],
            ImportModel::BEHAVIOR_DELETE
        );

        $this->assertSame([], $row->errors);
        $this->assertSame('old', $row->normalisedPath);
        $this->assertSame([1], $row->storeIds);
        $this->assertSame('manual', $row->source);
    }

    public function testDeleteStillRefusesARowThatIdentifiesNothing(): void
    {
        $row = $this->parse(['store_view_code' => 'nowhere', 'source' => 'robot'], ImportModel::BEHAVIOR_DELETE);

        $messages = $this->messages($row);
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('"store_view_code" has "nowhere"', $messages[0]);
        $this->assertStringContainsString('"request_path" is required', $messages[1]);
        $this->assertStringContainsString('"source" "robot" is not one of', $messages[2]);
    }

    /**
     * The store view IDs the target lookup was given, one entry per row read.
     *
     * @var array<int, int[]>
     */
    private array $resolvedStores = [];

    protected function setUp(): void
    {
        $this->resolvedStores = [];
    }

    /**
     * @dataProvider storesGivenToTheTargetLookup
     * @param string $cell
     * @param int[] $expected
     */
    #[DataProvider('storesGivenToTheTargetLookup')]
    public function testTheTargetIsLookedUpInTheRowsStoreViewsOrInAllWhenTheyCannotBeRead(
        string $cell,
        array $expected
    ): void {
        $this->parse(['request_path' => 'old', 'target' => 'new', 'store_view_code' => $cell]);

        $this->assertSame([$expected], $this->resolvedStores);
    }

    /**
     * @return array<string, array{0: string, 1: int[]}>
     */
    public static function storesGivenToTheTargetLookup(): array
    {
        return [
            'all'           => ['all', [0]],
            'two codes'     => ['german, default', [1, 2]],
            'an unknown one' => ['france', [0]],
            'none'          => ['', [0]],
        ];
    }

    public function testNonTextCellsAreReadAsTheirText(): void
    {
        $row = $this->parse([
            'request_path'    => 'old',
            'target'          => 'new',
            'redirect_type'   => 302,
            'store_view_code' => 'all',
            'not_found_only'  => 1,
            'is_active'       => 0,
            'comment'         => 5,
        ]);

        $this->assertSame([], $row->errors);
        $this->assertSame(302, $row->redirectType);
        $this->assertTrue($row->notFoundOnly);
        $this->assertFalse($row->isActive);
        $this->assertSame('5', $row->comment);
    }

    public function testCellsAreTrimmed(): void
    {
        $row = $this->parse([
            'request_path'    => "  old \n",
            'target'          => ' new ',
            'redirect_type'   => ' 302 ',
            'store_view_code' => ' all ',
            'expires_at'      => ' 2030-01-01 00:00:00 ',
            'source'          => ' auto ',
            'not_found_only'  => '1',
        ]);

        $this->assertSame([], $row->errors);
        $this->assertSame('old', $row->requestPath);
        $this->assertSame(302, $row->redirectType);
        $this->assertSame('2030-01-01 00:00:00', $row->expiresAt);
        $this->assertSame('auto', $row->source);
    }

    /**
     * @dataProvider notNumbers
     * @param string $cell
     */
    #[DataProvider('notNumbers')]
    public function testAStatusThatIsNotWhollyANumberIsReportedAndTheDefaultStandsIn(string $cell): void
    {
        $row = $this->parse([
            'request_path' => 'old', 'target' => 'new', 'store_view_code' => 'all', 'redirect_type' => $cell,
        ]);

        $this->assertSame(
            ['"redirect_type" "' . $cell . '" is not a number. Use one of: 301, 302, 307, 308, 410.'],
            $this->messages($row)
        );
        $this->assertSame(301, $row->redirectType);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notNumbers(): array
    {
        return ['text first' => ['x301'], 'text after' => ['302x'], 'words' => ['permanent'], 'a sign' => ['-301']];
    }

    public function testAYesNoCellIsReportedWithItsExactWords(): void
    {
        $row = $this->parse([
            'request_path' => 'old', 'target' => 'new', 'store_view_code' => 'all', 'is_active' => 'maybe',
        ]);

        $this->assertSame(['"is_active" "maybe" must be 1 or 0 (or yes, no, true, false).'], $this->messages($row));
        $this->assertTrue($row->isActive, 'The default stands in.');
    }

    public function testEveryNotationOfYesAndNoIsRead(): void
    {
        $notations = ['1' => true, 'Yes' => true, 'TRUE' => true, '0' => false, 'no' => false, 'False' => false];
        foreach ($notations as $cell => $value) {
            $row = $this->parse([
                'request_path'    => 'old',
                'target'          => 'new',
                'store_view_code' => 'all',
                'not_found_only'  => (string) $cell,
            ]);
            $this->assertSame([], $row->errors, (string) $cell);
            $this->assertSame($value, $row->notFoundOnly, (string) $cell);
        }
    }

    public function testAProblemWithTheTargetOnlyHidesTheValidatorsRepeatWhenItNamesTheColumnInQuotes(): void
    {
        foreach (['quote-after', 'quote-before'] as $cell) {
            $row = $this->parse(['request_path' => 'old', 'target' => $cell, 'store_view_code' => 'all']);

            $this->assertCount(2, $row->errors, $cell . ': ' . implode(' | ', $this->messages($row)));
            $this->assertStringContainsString('"target" is required', $this->messages($row)[1]);
        }
    }

    public function testTargetAndStoreProblemsTogetherHideTheirRepeatsButNotAnotherProblem(): void
    {
        $both = $this->parse(['request_path' => 'old', 'target' => 'product:NOPE', 'store_view_code' => 'france']);
        $this->assertCount(2, $both->errors, implode(' | ', $this->messages($both)));

        $other = $this->parse([
            'request_path' => 'old', 'target' => 'javascript:alert(1)', 'store_view_code' => 'france',
        ]);
        $messages = $this->messages($other);
        $this->assertCount(2, $messages, implode(' | ', $messages));
        $this->assertStringContainsString('"store_view_code" has "france"', $messages[0]);
        $this->assertStringContainsString('"target" uses the "javascript:" scheme', $messages[1]);
    }

    public function testTheProblemsAreRenderedPhrasesAndAnExistingPhraseIsKept(): void
    {
        $row = $this->parse(['store_view_code' => 'default'], ImportModel::BEHAVIOR_DELETE);

        $this->assertCount(1, $row->errors);
        $this->assertInstanceOf(\Magento\Framework\Phrase::class, $row->errors[0]);
        $this->assertSame('"%1" is required: the path of the rule to delete.', $row->errors[0]->getText());

        $text = $this->parse(['request_path' => 'old', 'target' => 'new', 'store_view_code' => 'france']);
        $this->assertInstanceOf(\Magento\Framework\Phrase::class, $text->errors[0]);
        $this->assertSame('%1', $text->errors[0]->getText(), 'A message that was text is wrapped once.');
    }

    public function testADeleteRowsProblemsAreWordedExactly(): void
    {
        $row = $this->parse(['source' => 'robot'], ImportModel::BEHAVIOR_DELETE);

        $this->assertSame(
            [
                '"store_view_code" is required: use "all" for every store, or list store codes separated by commas.',
                '"request_path" is required: the path of the rule to delete.',
                '"source" "robot" is not one of: manual, auto.',
            ],
            $this->messages($row)
        );
    }

    /**
     * @param array<string, string|int|null> $cells
     * @param string $behavior
     * @return Row
     */
    private function parse(array $cells, string $behavior = ImportModel::BEHAVIOR_APPEND): Row
    {
        $pathNormaliser = new PathNormaliser();
        $guard          = new FormulaGuard();

        return (new RowParser(
            $this->storeViewCodes(),
            $this->targetReference(),
            $this->ruleBuilder(),
            $this->validator($pathNormaliser),
            $pathNormaliser,
            $guard
        ))->parse(3, $cells, $behavior);
    }

    /**
     * @param Row $row
     * @return string[]
     */
    private function messages(Row $row): array
    {
        return array_map(static fn ($error): string => (string) $error, $row->errors);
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
     * Plain targets stay URLs, `product:ABC` is product 42, `product:NOPE` does not resolve.
     *
     * @return TargetReference
     */
    private function targetReference(): TargetReference
    {
        $reference = $this->createStub(TargetReference::class);
        $reference->method('resolve')->willReturnCallback(function (string $cell, array $storeIds = []): array {
            $this->resolvedStores[] = $storeIds;
            if ($cell === 'product:NOPE') {
                throw new LocalizedException(__('"target" "product:NOPE": no product has that SKU.'));
            }
            if ($cell === 'quote-after') {
                throw new LocalizedException(__('A problem with the target" cell.'));
            }
            if ($cell === 'quote-before') {
                throw new LocalizedException(__('A problem with the "target cell.'));
            }
            if ($cell === 'product:ABC') {
                return ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42];
            }

            return ['target_type' => 'url', 'target_path' => $cell === '' ? null : $cell, 'target_entity_id' => null];
        });

        return $reference;
    }

    /**
     * The real mapping of a row onto a rule, with the rule built by hand: the factory is generated.
     *
     * @return RuleBuilder
     */
    private function ruleBuilder(): RuleBuilder
    {
        $resource = $this->createStub(RedirectResource::class);
        $resource->method('getIdFieldName')->willReturn('redirect_id');
        $newRule = fn (): Redirect => new Redirect(
            $this->createStub(Context::class),
            $this->createStub(Registry::class),
            $this->createStub(ExtensionAttributesFactory::class),
            $this->createStub(AttributeValueFactory::class),
            $resource
        );

        return new class ($newRule) extends RuleBuilder {
            /**
             * @param \Closure $newRule
             */
            public function __construct(private readonly \Closure $newRule)
            {
            }

            /**
             * @param Row $row
             * @return RedirectInterface
             */
            public function build(Row $row): RedirectInterface
            {
                $rule = ($this->newRule)();
                $this->apply($rule, $row);

                return $rule;
            }
        };
    }

    /**
     * @param PathNormaliser $pathNormaliser
     * @return Validator
     */
    private function validator(PathNormaliser $pathNormaliser): Validator
    {
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $store        = $this->createStub(StoreInterface::class);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([0 => $store, 1 => $store, 2 => $store]);

        $storeRootCategory = $this->createStub(StoreRootCategory::class);

        return new Validator($pathNormaliser, $dateTime, $storeManager, new UrlParts(), $storeRootCategory);
    }
}

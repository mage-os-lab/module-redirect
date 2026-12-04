<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Import;

use Magento\ImportExport\Model\Import as ImportModel;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Import\Plan;
use MageOS\Redirect\Model\Import\Planner;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\StoredRules;
use MageOS\Redirect\Model\Import\StoreViewCodes;
use PHPUnit\Framework\TestCase;

/**
 * What each behaviour does with a whole file (docs/import-export.md says the same in prose): an update
 * only for an exactly matching rule, a conflict for a partial overlap, Replace removing what the file
 * doesn't list but only among its own sources, Delete refusing a row that finds nothing.
 *
 * Stored rules are doubled: STORED maps a rule ID to its store views and its path/source.
 */
class PlannerTest extends TestCase
{
    /**
     * Rule ID => [stored path, source, store view IDs].
     *
     * @var array<int, array{0: string, 1: string, 2: int[]}>
     */
    private array $stored = [];

    /**
     * The sources Replace asked for.
     *
     * @var string[][]
     */
    private array $sourcesAsked = [];

    protected function setUp(): void
    {
        $this->stored       = [];
        $this->sourcesAsked = [];
    }

    public function testAnUnknownRuleIsCreated(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'old', [1])]);

        $this->assertTrue($plan->isValid());
        $this->assertCount(1, $plan->creates);
        $this->assertSame([], $plan->updates);
    }

    public function testARuleWithTheSamePathSourceAndStoreViewsIsUpdated(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'old', [1, 2])]);

        $this->assertTrue($plan->isValid());
        $this->assertSame([7], array_keys($plan->updates));
        $this->assertSame([], $plan->creates);
    }

    public function testASameNamedRuleOfAnotherSourceIsNotTheSameRule(): void
    {
        $this->stored = [7 => ['old', 'auto', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'old', [1])]);

        $this->assertCount(1, $plan->creates);
        $this->assertSame([], $plan->updates);
    }

    public function testAnOverlapWithOtherStoreViewsIsAConflictNamingTheRule(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(4, 'old', [1])]);

        $this->assertFalse($plan->isValid());
        $this->assertSame([4], array_keys($plan->errors));
        $message = (string) $plan->errors[4][0];
        $this->assertStringContainsString('rule 7 (stores default, german)', $message);
        $this->assertStringContainsString('exactly the row\'s', $message);
    }

    public function testRowsThatShareAStoreViewAreRefusedAndTheLaterOneIsNamed(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [
            $this->row(0, 'Old', [1]),
            $this->row(5, 'old', [1, 2]),
        ]);

        $this->assertSame([5], array_keys($plan->errors));
        $this->assertStringContainsString('Row 6 repeats row 1', (string) $plan->errors[5][0]);
    }

    public function testRowsForDifferentStoreViewsAreTwoRules(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [
            $this->row(0, 'old', [1]),
            $this->row(1, 'old', [2]),
        ]);

        $this->assertTrue($plan->isValid());
        $this->assertCount(2, $plan->creates);
    }

    public function testCreatesKeepTheFilesOrder(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(2, 'c', [1]), $this->row(0, 'a', [1])]);

        $this->assertSame([0, 2], array_map(static fn (Row $row): int => $row->key, $plan->creates));
    }

    public function testReplaceDeletesTheRulesTheFileDoesNotListAmongItsSources(): void
    {
        $this->stored = [
            1 => ['kept', 'manual', [1]],
            2 => ['gone', 'manual', [1]],
            3 => ['auto-rule', 'auto', [1]],
        ];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'kept', [1]), $this->row(1, 'fresh', [1])]);

        $this->assertTrue($plan->isValid());
        $this->assertSame([2], $plan->deleteIds);
        $this->assertSame([1], array_keys($plan->updates));
        $this->assertCount(1, $plan->creates);
        $this->assertSame([['manual']], $this->sourcesAsked, 'The automatic rules were never in scope.');
    }

    public function testReplaceOverASourceCoversEveryRuleOfThatSource(): void
    {
        $this->stored = [1 => ['a', 'manual', [1]], 2 => ['b', 'auto', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'a', [1]), $this->row(1, 'b', [1], 'auto')]);

        $this->assertSame([], $plan->deleteIds);
        $this->assertSame([1, 2], array_keys($plan->updates));
    }

    public function testReplaceReplacesAnOverlappingRuleInsteadOfCallingItAConflict(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'old', [1])]);

        $this->assertTrue($plan->isValid());
        $this->assertSame([7], $plan->deleteIds);
        $this->assertCount(1, $plan->creates);
    }

    public function testAnEmptyFileReplacesNothing(): void
    {
        $this->stored = [7 => ['old', 'manual', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, []);

        $this->assertSame([], $plan->deleteIds);
    }

    public function testDeleteRemovesTheRuleItIdentifies(): void
    {
        $this->stored = [7 => ['old', 'manual', [1]], 8 => ['other', 'manual', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'old', [1])]);

        $this->assertTrue($plan->isValid());
        $this->assertSame([7], $plan->deleteIds);
    }

    public function testDeleteRefusesARowThatMatchesNothing(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(3, 'old', [1])]);

        $this->assertSame([3], array_keys($plan->errors));
        $this->assertStringContainsString('nothing to delete', (string) $plan->errors[3][0]);
    }

    public function testDeleteTellsWhichStoreViewsToListWhenOnlyOneOverlaps(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'old', [1])]);

        $message = (string) $plan->errors[0][0];
        $this->assertStringContainsString('rule 7, which covers stores default, german', $message);
        $this->assertSame([], $plan->deleteIds);
    }

    public function testARepeatedRowIsWordedExactlyAndTheLaterRowInTheFileIsTheOneNamed(): void
    {
        // Given out of order: the plan still reads the file from the top.
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(5, 'old', [1]), $this->row(0, 'OLD', [1])]);

        $this->assertSame([5], array_keys($plan->errors));
        $this->assertCount(1, $plan->errors[5]);
        $this->assertSame(
            'Row 6 repeats row 1: the same "request_path", "source" and store. A rule can appear once for each'
            . ' store.',
            (string) $plan->errors[5][0]
        );
        $this->assertSame([0], array_map(static fn (Row $row): int => $row->key, $plan->creates));
    }

    public function testRowsOfAnotherSourceAreNotRepeats(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [
            $this->row(0, 'old', [1]),
            $this->row(1, 'old', [1], 'auto'),
        ]);

        $this->assertTrue($plan->isValid());
        $this->assertCount(2, $plan->creates);
    }

    public function testAnAddUpdateConflictIsWordedExactly(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]], 8 => ['old', 'manual', [2, 3]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(4, 'old', [2])]);

        $this->assertSame(
            'Another rule already uses "request_path" "old" with "source" "manual" in some of this row\'s stores'
            . ' (german): rule 7 (stores default, german); rule 8 (stores german, 3). Add/Update only changes a rule'
            . ' whose stores are exactly the row\'s. List the same stores as that rule, delete it first, or use'
            . ' Replace.',
            (string) $plan->errors[4][0]
        );
        $this->assertSame([], $plan->creates);
        $this->assertSame([], $plan->updates);
    }

    public function testOfTwoStoredRulesWithTheSameStoresOnlyTheFirstIsTheOneIdentified(): void
    {
        $this->stored = [7 => ['old', 'manual', [1]], 8 => ['old', 'manual', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'old', [1])]);

        $this->assertSame([], $plan->updates);
        $this->assertStringContainsString('rule 8 (stores default)', (string) $plan->errors[0][0]);
        $this->assertStringNotContainsString('rule 7', (string) $plan->errors[0][0]);
    }

    public function testAReplaceThatCreatesAfterADeferralStillKeepsTheFilesOrder(): void
    {
        $this->stored = [7 => ['a', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'a', [1]), $this->row(1, 'b', [1])]);

        $this->assertSame([0, 1], array_map(static fn (Row $row): int => $row->key, $plan->creates));
        $this->assertSame([7], $plan->deleteIds);
    }

    public function testDeleteWithNothingFoundIsWordedExactly(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(3, 'Old', [1, 2], 'auto')]);

        $this->assertSame(
            'No rule has "request_path" "Old", "source" "auto" and exactly the stores default, german, so there is'
            . ' nothing to delete.',
            (string) $plan->errors[3][0]
        );
        $this->assertSame([], $plan->deleteIds);
    }

    public function testDeleteNamingOnlyOverlappingStoresIsWordedExactly(): void
    {
        $this->stored = [7 => ['old', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'old', [1])]);

        $this->assertSame(
            'No rule has "request_path" "old", "source" "manual" and exactly the stores default, so there is'
            . ' nothing to delete. A rule with that path is rule 7, which covers stores default, german; list'
            . ' exactly those to delete it.',
            (string) $plan->errors[0][0]
        );
    }

    public function testDeleteOfTwoRowsForTheSameRuleListsItOnceAndTheOtherRuleIsKept(): void
    {
        $this->stored = [7 => ['old', 'manual', [1]], 8 => ['old', 'manual', [2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'old', [1]), $this->row(1, 'old', [2])]);

        $this->assertSame([7, 8], $plan->deleteIds);
        $this->assertSame([], $plan->errors);
    }

    public function testReplaceDeletesAnOverlappedRuleOnceEvenWhenTwoRowsReplaceIt(): void
    {
        $this->stored = [7 => ['a', 'manual', [1, 2]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'a', [1]), $this->row(1, 'a', [2])]);

        $this->assertSame([7], $plan->deleteIds);
        $this->assertCount(2, $plan->creates);
    }

    public function testReplaceReadsTheSourcesOfAFileOnceEach(): void
    {
        $this->stored = [];

        $this->plan(ImportModel::BEHAVIOR_REPLACE, [
            $this->row(0, 'a', [1]),
            $this->row(1, 'c', [1]),
            $this->row(2, 'b', [1], 'auto'),
        ]);

        $this->assertSame([['manual', 'auto']], $this->sourcesAsked);
    }

    public function testPathsThatDifferOnlyInTheCaseOfANonAsciiLetterAreTheSameRule(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'Éa', [1]), $this->row(1, 'éa', [1])]);

        $this->assertSame([1], array_keys($plan->errors));
    }

    public function testThePathAndTheSourceAreKeptApartWhenComparingRows(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [
            $this->row(0, 'ax', [1], 'b'),
            $this->row(1, 'a', [1], 'xb'),
        ]);

        $this->assertTrue($plan->isValid());
        $this->assertCount(2, $plan->creates);
    }

    public function testARefusedRowDoesNotStopTheRowsAfterIt(): void
    {
        $plan = $this->plan(ImportModel::BEHAVIOR_APPEND, [
            $this->row(0, 'a', [1]),
            $this->row(1, 'a', [1]),
            $this->row(2, 'c', [1]),
        ]);

        $this->assertSame([1], array_keys($plan->errors));
        $this->assertSame([0, 2], array_map(static fn (Row $row): int => $row->key, $plan->creates));
    }

    public function testADeleteRowThatFindsNothingDoesNotStopTheRowsAfterIt(): void
    {
        $this->stored = [7 => ['b', 'manual', [1]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'a', [1]), $this->row(1, 'b', [1])]);

        $this->assertSame([0], array_keys($plan->errors));
        $this->assertSame([7], $plan->deleteIds);
    }

    public function testAReplacedOverlapIsNotAConflictJustBecauseAnotherRuleIsUpdated(): void
    {
        $this->stored = [7 => ['b', 'manual', [1, 2]], 8 => ['a', 'manual', [3]]];

        $plan = $this->plan(ImportModel::BEHAVIOR_REPLACE, [$this->row(0, 'a', [3]), $this->row(1, 'b', [1])]);

        $this->assertTrue($plan->isValid());
        $this->assertSame([8], array_keys($plan->updates));
        $this->assertSame([1], array_map(static fn (Row $row): int => $row->key, $plan->creates));
        $this->assertSame([7], $plan->deleteIds);
    }

    public function testAddUpdateAndDeleteNeverAskForTheRulesOfASource(): void
    {
        $this->plan(ImportModel::BEHAVIOR_APPEND, [$this->row(0, 'a', [1])]);
        $this->plan(ImportModel::BEHAVIOR_DELETE, [$this->row(0, 'a', [1])]);

        $this->assertSame([], $this->sourcesAsked);
    }

    /**
     * @param string $behavior
     * @param Row[] $rows
     * @return Plan
     */
    private function plan(string $behavior, array $rows): Plan
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[$row->key] = $row;
        }

        return $this->planner()->plan($behavior, $keyed);
    }

    /**
     * @param int $key
     * @param string $path
     * @param int[] $storeIds
     * @param string $source
     * @return Row
     */
    private function row(int $key, string $path, array $storeIds, string $source = 'manual'): Row
    {
        return new Row($key, $path, $path, $storeIds, $source, targetPath: 'new');
    }

    /**
     * @return Planner
     */
    private function planner(): Planner
    {
        $stored = $this->createStub(StoredRules::class);
        $stored->method('covering')->willReturnCallback(
            function (string $path, string $source, array $storeIds): array {
                $found = [];
                foreach ($this->stored as $id => [$storedPath, $storedSource, $storedStores]) {
                    $covered = array_values(array_intersect($storedStores, $storeIds));
                    if (strcasecmp($storedPath, $path) === 0 && $storedSource === $source && $covered !== []) {
                        $found[$id] = $covered;
                    }
                }

                return $found;
            }
        );
        $stored->method('storeIds')->willReturnCallback(
            fn (array $ids): array => array_map(fn (int $id): array => $this->stored[$id][2], array_combine($ids, $ids))
        );
        $stored->method('idsBySource')->willReturnCallback(function (array $sources): array {
            $this->sourcesAsked[] = $sources;

            return array_keys(array_filter(
                $this->stored,
                static fn (array $rule): bool => \in_array($rule[1], $sources, true)
            ));
        });

        $default = $this->createStub(StoreInterface::class);
        $default->method('getId')->willReturn('1');
        $german = $this->createStub(StoreInterface::class);
        $german->method('getId')->willReturn('2');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn(['default' => $default, 'german' => $german]);

        return new Planner($stored, new StoreViewCodes($storeManager));
    }
}

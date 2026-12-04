<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Automatic\ResourceModel\ExistingRules;
use MageOS\Redirect\Model\Automatic\RuleCreator;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RuleBuilder;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use PHPUnit\Framework\TestCase;

/**
 * The rules made for removed URLs (PLAN-I §6.8; AC-22, AC-25).
 */
class RuleCreatorTest extends TestCase
{
    /**
     * The rows handed to the rule builder, in order.
     *
     * @var Row[]
     */
    private array $rows = [];

    /**
     * Paths the double database says already have a rule, by store view.
     *
     * @var array<int, string[]>
     */
    private array $covered = [];

    /**
     * Rules the double repository was asked to save.
     *
     * @var RedirectInterface[]
     */
    private array $saved = [];

    /**
     * The settings: lifetime days and redirect type.
     *
     * @var array{days: int|null, type: int}
     */
    private array $settings = ['days' => null, 'type' => 301];

    /**
     * Store views whose configured redirect type is invalid (the config answers null).
     *
     * @var int[]
     */
    private array $invalidTypeStores = [];

    /**
     * Paths whose save fails.
     *
     * @var string[]
     */
    private array $failing = [];

    public function testARuleIsMadeNotFoundOnlyAutomaticAndAimedAtTheCategory(): void
    {
        $this->settings = ['days' => null, 'type' => 308];

        $created = $this->creator()->create([$this->entry('/Old/Shoe.html/', 2, 7, 33)]);

        $this->assertSame(1, $created);
        $row = $this->rows[0];
        $this->assertSame('Old/Shoe.html', $row->requestPath);
        $this->assertSame('Old/Shoe.html', $row->normalisedPath);
        $this->assertSame([2], $row->storeIds);
        $this->assertSame('auto', $row->source);
        $this->assertSame('category', $row->targetType);
        $this->assertNull($row->targetPath);
        $this->assertSame(33, $row->targetEntityId);
        $this->assertSame(308, $row->redirectType);
        $this->assertTrue($row->notFoundOnly);
        $this->assertTrue($row->isActive);
        $this->assertNull($row->expiresAt);
        $this->assertSame(10, $row->sortOrder, 'An automatic rule yields to an equally specific manual one.');
        $this->assertSame('Created automatically when product 7 was removed.', $row->comment);
        $this->assertCount(1, $this->saved);
    }

    public function testAnInvalidTypeCreatesNothingForThatStoreViewButTheOthersStillGetRules(): void
    {
        $this->invalidTypeStores = [1];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'automatic_invalid_type',
            $this->anything(),
            ['store_views' => [1 => 2]]
        );

        $created = $this->creator(1_800_000_000, $throttle)->create([
            $this->entry('a.html', 1),
            $this->entry('b.html', 1),
            $this->entry('c.html', 2),
        ]);

        $this->assertSame(1, $created);
        $this->assertSame([[2], 'c.html'], [$this->rows[0]->storeIds, $this->rows[0]->requestPath]);
    }

    public function testA410TypeMakesGoneRulesWithACategoryTarget(): void
    {
        $this->settings = ['days' => null, 'type' => 410];

        $this->creator()->create([$this->entry('a.html', 1, 5, 9)]);

        $this->assertSame(410, $this->rows[0]->redirectType);
        $this->assertSame(9, $this->rows[0]->targetEntityId);
        $this->assertTrue($this->rows[0]->notFoundOnly);
    }

    public function testTheLifetimeSetsAnExpiryInUtc(): void
    {
        $this->settings = ['days' => 30, 'type' => 301];

        $this->creator(1_800_000_000)->create([$this->entry('a.html')]);

        $this->assertSame(gmdate('Y-m-d H:i:s', 1_800_000_000 + 30 * 86400), $this->rows[0]->expiresAt);
    }

    public function testAPathThatAlreadyHasARuleInTheStoreViewIsSkippedWhateverItsCase(): void
    {
        $this->covered = [1 => ['A.html']];

        $created = $this->creator()->create([
            $this->entry('a.html', 1),
            $this->entry('b.html', 1),
            $this->entry('a.html', 2),
        ]);

        $this->assertSame(2, $created);
        $this->assertSame(
            ['b.html', 'a.html'],
            array_map(static fn (Row $row): string => $row->requestPath, $this->rows)
        );
    }

    public function testAPathListedTwiceMakesOneRuleFromTheFirstEntry(): void
    {
        $created = $this->creator()->create([
            $this->entry('a.html', 1, 5, 9),
            $this->entry('A.html', 1, 6, 10),
            $this->entry('/a.html', 1, 7, 11),
        ]);

        $this->assertSame(1, $created);
        $this->assertSame(9, $this->rows[0]->targetEntityId);
    }

    public function testWhenEverythingIsAlreadyCoveredNothingIsCreated(): void
    {
        $this->covered = [1 => ['a.HTML']];

        $this->assertSame(0, $this->creator()->create([$this->entry('A.html')]));
        $this->assertSame([], $this->saved);
    }

    public function testAnEntryWithNoPathLeftIsSkippedAndTheRestStillGoThrough(): void
    {
        $this->assertSame(1, $this->creator()->create([$this->entry('/'), $this->entry('ok.html')]));
    }

    public function testTheStoredFormOfEachPathIsWhatTheDatabaseIsAskedAbout(): void
    {
        $existing = $this->createMock(ExistingRules::class);
        $existing->expects($this->once())->method('findCovered')
            ->with($this->identicalTo(['a.html', 'b.html']), $this->identicalTo(1))
            ->willReturn([]);

        $this->creator(1_800_000_000, null, null, $existing)->create([
            $this->entry('/a.html/'),
            $this->entry('b.html'),
        ]);
    }

    public function testAPathWithAStarOrAQuestionMarkIsSkippedAndLoggedOnce(): void
    {
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'automatic_skipped_path',
            $this->stringContains('"*" or "?"'),
            ['count' => 2, 'paths' => ['a*b.html', 'c.html?x=1']]
        );

        $created = $this->creator(1_800_000_000, $throttle)->create([
            $this->entry('a*b.html'),
            $this->entry('ok.html'),
            $this->entry('c.html?x=1'),
        ]);

        $this->assertSame(1, $created);
        $this->assertSame('ok.html', $this->rows[0]->requestPath);
    }

    public function testNothingToDoCostsNothing(): void
    {
        $buffer = $this->createMock(ChangeBuffer::class);
        $buffer->expects($this->never())->method('collect');

        $this->assertSame(0, $this->creator(1_800_000_000, null, $buffer)->create([]));
        $this->assertSame(0, $this->creator(1_800_000_000, null, $buffer)->create([$this->entry('/')]));
    }

    public function testEveryRuleOfAnOperationIsSavedInsideOneChangeBuffer(): void
    {
        $buffer = $this->createMock(ChangeBuffer::class);
        $buffer->expects($this->once())->method('collect')->willReturnCallback(
            function (callable $work): void {
                $this->assertSame([], $this->saved);
                $work();
                $this->assertCount(2, $this->saved);
            }
        );

        $this->creator(1_800_000_000, null, $buffer)->create([$this->entry('a.html'), $this->entry('b.html')]);
    }

    public function testARuleThatCannotBeSavedIsLoggedAndTheOthersAreStillMade(): void
    {
        $this->failing = ['a.html'];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('critical')->with(
            'automatic_create_failed',
            $this->logicalNot($this->logicalOr(
                $this->stringContains('a.html'),
                $this->stringContains('disk full')
            )),
            ['count' => 1, 'failures' => [['path' => 'a.html', 'store_id' => 1, 'error' => 'disk full']]]
        );

        $created = $this->creator(1_800_000_000, $throttle)->create([$this->entry('a.html'), $this->entry('b.html')]);

        $this->assertSame(1, $created);
        $this->assertCount(1, $this->saved);
    }

    /**
     * @param string $path
     * @param int $storeId
     * @param int $productId
     * @param int $categoryId
     * @return array{product_id: int, store_id: int, request_path: string, category_id: int}
     */
    private function entry(string $path, int $storeId = 1, int $productId = 5, int $categoryId = 9): array
    {
        return [
            'product_id'   => $productId,
            'store_id'     => $storeId,
            'request_path' => $path,
            'category_id'  => $categoryId,
        ];
    }

    /**
     * @param int $now
     * @param Throttle|null $throttle
     * @param ChangeBuffer|null $buffer
     * @return RuleCreator
     */
    private function creator(
        int $now = 1_800_000_000,
        ?Throttle $throttle = null,
        ?ChangeBuffer $buffer = null,
        ?ExistingRules $existing = null
    ): RuleCreator {
        $this->rows  = [];
        $this->saved = [];

        $builder = $this->createStub(RuleBuilder::class);
        $builder->method('build')->willReturnCallback(function (Row $row): RedirectInterface {
            $this->rows[] = $row;
            $rule = $this->createStub(RedirectInterface::class);
            $rule->method('getRequestPath')->willReturn($row->requestPath);

            return $rule;
        });

        $repository = $this->createStub(RedirectRepositoryInterface::class);
        $repository->method('save')->willReturnCallback(function (RedirectInterface $rule): RedirectInterface {
            if (\in_array($rule->getRequestPath(), $this->failing, true)) {
                throw new CouldNotSaveException(new Phrase('disk full'));
            }
            $this->saved[] = $rule;

            return $rule;
        });

        if ($existing === null) {
            $existing = $this->createStub(ExistingRules::class);
            $existing->method('findCovered')->willReturnCallback(
                fn (array $paths, int $storeId): array => $this->covered[$storeId] ?? []
            );
        }

        if ($buffer === null) {
            $buffer = $this->createStub(ChangeBuffer::class);
            $buffer->method('collect')->willReturnCallback(static fn (callable $work): mixed => $work());
        }

        $config = $this->createStub(Config::class);
        $config->method('getAutomaticLifetimeDays')->willReturnCallback(fn (): ?int => $this->settings['days']);
        $config->method('getAutomaticRedirectType')->willReturnCallback(
            fn (int $storeId): ?int
                => \in_array($storeId, $this->invalidTypeStores, true) ? null : $this->settings['type']
        );

        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn($now);

        return new RuleCreator(
            $repository,
            $builder,
            new PathNormaliser(),
            $existing,
            $buffer,
            $config,
            $dateTime,
            $throttle ?? $this->createStub(Throttle::class)
        );
    }
}

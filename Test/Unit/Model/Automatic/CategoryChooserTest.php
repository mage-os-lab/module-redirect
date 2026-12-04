<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Automatic;

use MageOS\Redirect\Model\Automatic\CategoryChooser;
use MageOS\Redirect\Model\Automatic\ResourceModel\AssignedCategories;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use PHPUnit\Framework\TestCase;

/**
 * CategoryChooser's rules (PLAN-I §6.8; AC-26): the URL's own category if reachable, else the
 * deepest reachable assigned one. The resource model returns the assignments already in the
 * documented order (deepest, lowest position, lowest ID), which AssignedCategories' integration
 * test checks; this test covers what the chooser does with them.
 */
class CategoryChooserTest extends TestCase
{
    /**
     * Reachable categories: "store/category" => path.
     *
     * @var array<string, string>
     */
    private array $reachable = [];

    /**
     * Assignments by product, best first.
     *
     * @var array<int, list<int>>
     */
    private array $assignments = [];

    /**
     * How many times the assignments were read.
     *
     * @var int
     */
    private int $assignmentReads = 0;

    public function testTheUrlsOwnCategoryWinsWhenReachable(): void
    {
        $this->reachable = ['1/20' => 'own.html', '1/30' => 'deep.html'];
        $this->assignments = [5 => [30]];

        $this->assertSame(
            ['category_id' => 20, 'request_path' => 'own.html'],
            $this->chooser()->choose(5, 1, 20)
        );
    }

    public function testAnUnreachableOwnCategoryFallsBackToTheFirstReachableAssigned(): void
    {
        $this->reachable = ['1/30' => 'deep.html', '1/31' => 'shallow.html'];
        $this->assignments = [5 => [29, 30, 31]];

        $this->assertSame(
            ['category_id' => 30, 'request_path' => 'deep.html'],
            $this->chooser()->choose(5, 1, 20)
        );
    }

    public function testReachabilityIsPerStoreView(): void
    {
        $this->reachable = ['2/30' => 'two.html'];
        $this->assignments = [5 => [30]];

        $this->assertNull($this->chooser()->choose(5, 1));
        $this->assertSame(
            ['category_id' => 30, 'request_path' => 'two.html'],
            $this->chooser()->choose(5, 2)
        );
    }

    public function testAProductWithNoReachableCategoryHasNone(): void
    {
        $this->assignments = [5 => [30]];

        $this->assertNull($this->chooser()->choose(5, 1));
        $this->assertNull($this->chooser()->choose(6, 1));
    }

    public function testPreloadReadsManyProductsInOneQueryAndOnlyOnce(): void
    {
        $this->reachable = ['1/30' => 'a.html', '1/31' => 'b.html'];
        $this->assignments = [5 => [30], 6 => [31]];
        $chooser = $this->chooser();

        $chooser->preload([5, 6]);
        $chooser->preload([5, 6]);

        $this->assertSame(30, $chooser->choose(5, 1)['category_id'] ?? null);
        $this->assertSame(31, $chooser->choose(6, 1)['category_id'] ?? null);
        $this->assertSame(1, $this->assignmentReads);
    }

    public function testPreloadAsksForEachMissingProductOnceAsIntegers(): void
    {
        $resource = $this->createMock(AssignedCategories::class);
        $resource->expects($this->exactly(2))->method('findByProducts')
            ->willReturnCallback(function (array $ids): array {
                static $call = 0;
                $this->assertSame(++$call === 1 ? [5, 6] : [7], $ids);

                return [];
            });
        $chooser = new CategoryChooser($resource, $this->createStub(Lookup::class));

        $chooser->preload([5, 5, '6']); // @phpstan-ignore argument.type
        $chooser->preload([5, 6, 7]);
    }

    public function testStoreViewAndCategoryIdsDoNotRunTogetherInTheMemo(): void
    {
        $this->reachable   = ['1/11' => 'a.html'];
        $this->assignments = [5 => [11], 6 => [1]];
        $chooser           = $this->chooser();

        $this->assertSame('a.html', $chooser->choose(5, 1)['request_path'] ?? null);
        $this->assertNull($chooser->choose(6, 11));
    }

    public function testResetForgetsWhatWasRead(): void
    {
        $this->reachable = ['1/30' => 'a.html'];
        $this->assignments = [5 => [30]];
        $chooser = $this->chooser();
        $chooser->choose(5, 1);

        $chooser->_resetState();
        $chooser->choose(5, 1);

        $this->assertSame(2, $this->assignmentReads);
    }

    public function testACategoryIsLookedUpOncePerStoreView(): void
    {
        $this->assignments = [5 => [30], 6 => [30]];
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->exactly(2))->method('findEntityPath')->willReturn(null);

        $chooser = new CategoryChooser($this->resource(), $lookup);
        $chooser->choose(5, 1);
        $chooser->choose(6, 1);
        $chooser->choose(6, 2);
    }

    /**
     * @return CategoryChooser
     */
    private function chooser(): CategoryChooser
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findEntityPath')->willReturnCallback(
            fn (string $type, int $id, int $storeId): ?string => $this->reachable[$storeId . '/' . $id] ?? null
        );

        return new CategoryChooser($this->resource(), $lookup);
    }

    /**
     * @return AssignedCategories
     */
    private function resource(): AssignedCategories
    {
        $resource = $this->createStub(AssignedCategories::class);
        $resource->method('findByProducts')->willReturnCallback(function (array $ids): array {
            $this->assignmentReads++;

            return array_intersect_key($this->assignments, array_flip($ids));
        });

        return $resource;
    }
}

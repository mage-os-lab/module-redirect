<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Redirect;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Serialize\SerializerInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Pattern;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The compiled pattern index: precedence (PLAN-I §6.4 step 5, AC-5), grouping, the rule cache, and
 * the request-scoped memo that a long-lived worker must be able to reset (AC-20).
 */
class PatternIndexTest extends TestCase
{
    /**
     * Each rung of the pattern ladder, with every rung above it tied: the expected winner comes
     * back first even though the database returned it last.
     *
     * @dataProvider ladder
     * @param array<int, array<string, mixed>> $rows Database order
     * @param int[] $order Expected rule IDs, best first
     */
    #[DataProvider('ladder')]
    public function testPatternsAreRankedByTheLadder(array $rows, array $order): void
    {
        $index = $this->index($rows)->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame($order, array_column($index['patterns'], 'redirect_id'));
    }

    /**
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: int[]}>
     */
    public static function ladder(): array
    {
        return [
            'longest literal prefix first' => [
                [self::row(1, 'blog/*'), self::row(2, 'blog/2024/*')],
                [2, 1],
            ],
            'prefix counted in characters, not bytes' => [
                [self::row(1, 'éé/*'), self::row(2, 'abcd/*')],
                [2, 1],
            ],
            'then fewest stars' => [
                [self::row(1, 'a/*/*'), self::row(2, 'a/*')],
                [2, 1],
            ],
            'then the store view before all store views' => [
                [self::row(1, 'a/*', ['store_id' => 0]), self::row(2, 'a/*', ['store_id' => 1])],
                [2, 1],
            ],
            'then the lower priority number' => [
                [self::row(1, 'a/*', ['sort_order' => 4]), self::row(2, 'a/*', ['sort_order' => 1])],
                [2, 1],
            ],
            'priority is not the source' => [
                [
                    self::row(1, 'a/*', ['sort_order' => 4]),
                    self::row(2, 'a/*', ['source' => 'auto', 'sort_order' => 3]),
                ],
                [2, 1],
            ],
            'then the lowest ID' => [
                [self::row(3, 'a/*', ['sort_order' => 2]), self::row(2, 'a/*', ['sort_order' => 2])],
                [2, 3],
            ],
            'the store view beats the priority' => [
                [self::row(1, 'a/*', ['store_id' => 0]), self::row(2, 'a/*', ['sort_order' => 90])],
                [2, 1],
            ],
            'stars beat the priority' => [
                [self::row(1, 'a/*/*'), self::row(2, 'a/*', ['sort_order' => 90])],
                [2, 1],
            ],
            'prefix beats the priority' => [
                [self::row(1, 'a/*'), self::row(2, 'a/b/*', ['sort_order' => 90])],
                [2, 1],
            ],
            'prefix beats the store view' => [
                [self::row(1, 'a/*', ['store_id' => 1]), self::row(2, 'a/b/*', ['store_id' => 0])],
                [2, 1],
            ],
            'stars beat the source' => [
                [self::row(1, 'a/*/*'), self::row(2, 'a/*', ['source' => 'auto', 'sort_order' => 10])],
                [2, 1],
            ],
        ];
    }

    public function testARuleForTheStoreViewAndAllStoreViewsIsKeptOnceAtTheStoreView(): void
    {
        $index = $this->index([self::row(5, 'a/*', ['store_id' => 0]), self::row(5, 'a/*', ['store_id' => 1])])
            ->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertCount(1, $index['patterns']);
        $this->assertSame(1, $index['patterns'][0]['store_id']);
    }

    public function testEachPatternIsCompiledForTheCaseSetting(): void
    {
        $rows = [self::row(1, 'Blog/*'), self::row(2, '*.html'), self::row(3, 'p?x=*')];

        $insensitive = $this->index($rows)->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $sensitive   = $this->index($rows)->get(1, RedirectMatcherInterface::STAGE_ALWAYS, true);

        $this->assertSame((new Pattern())->compile('Blog/*', false), $insensitive['patterns'][0]['regex']);
        $this->assertSame((new Pattern())->compile('Blog/*', true), $sensitive['patterns'][0]['regex']);
        $this->assertNotSame($insensitive['patterns'][0]['regex'], $sensitive['patterns'][0]['regex']);
        // Ranked by literal prefix: Blog/ (5), p?x= (4), then *.html (0).
        $this->assertSame([1, 3, 2], array_column($insensitive['patterns'], 'redirect_id'));
        $this->assertSame(['blog' => [0], 'p' => [1]], $insensitive['groups']);
        $this->assertSame(['Blog' => [0], 'p' => [1]], $sensitive['groups']);
        $this->assertSame([2], $insensitive['leading']);
        $this->assertSame([false, true, false], array_column($insensitive['patterns'], 'query'));
    }

    public function testCandidatesAreTheRequestsGroupAndTheLeadingGroupInOrder(): void
    {
        $patternIndex = $this->index([
            self::row(1, 'blog/2024/*'),
            self::row(2, '*/post'),
            self::row(3, 'shop/*'),
            self::row(4, 'blog/*'),
            self::row(5, '*'),
        ]);
        $index = $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame(
            [1, 4, 2, 5],
            array_column($patternIndex->candidates($index, 'Blog/2024/post', false), 'redirect_id')
        );
        $this->assertSame(
            [2, 5],
            array_column($patternIndex->candidates($index, 'other/post', false), 'redirect_id')
        );
    }

    public function testCandidatesOfAnEmptyIndexAreNone(): void
    {
        $patternIndex = $this->index([]);
        $index        = $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame([], $patternIndex->candidates($index, 'blog/post', false));
    }

    /**
     * @dataProvider ruleFlags
     * @param array<int, array<string, mixed>> $patterns
     * @param bool $exact
     * @param bool $hasRules
     */
    #[DataProvider('ruleFlags')]
    public function testWhetherTheStoreViewHasRules(array $patterns, bool $exact, bool $hasRules): void
    {
        $patternIndex = $this->index($patterns, $exact);
        $index        = $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame($hasRules, $patternIndex->hasRules($index));
        $this->assertSame($exact, $patternIndex->hasExactRules($index));
    }

    /**
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: bool, 2: bool}>
     */
    public static function ruleFlags(): array
    {
        return [
            'nothing'       => [[], false, false],
            'exact only'    => [[], true, true],
            'patterns only' => [[self::row(1, 'a/*')], false, true],
            'both'          => [[self::row(1, 'a/*')], true, true],
        ];
    }

    /**
     * @dataProvider stages
     * @param string $stage
     * @param bool $notFoundOnly
     */
    #[DataProvider('stages')]
    public function testTheStageSelectsTheRules(string $stage, bool $notFoundOnly): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->once())->method('findPatterns')->with(7, $notFoundOnly)->willReturn([]);
        $lookup->expects($this->once())->method('hasExactRules')->with(7, $notFoundOnly)->willReturn(false);

        $this->patternIndex($lookup, $this->emptyCache())->get(7, $stage, false);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function stages(): array
    {
        return [
            'always'    => [RedirectMatcherInterface::STAGE_ALWAYS, false],
            'not found' => [RedirectMatcherInterface::STAGE_NOT_FOUND, true],
        ];
    }

    public function testAnUnknownStageIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->index([])->load(1, 'sometimes', false);
    }

    public function testABuiltIndexIsStoredUnderAKeyPerStoreViewStageAndCaseSetting(): void
    {
        $saved        = [];
        $patternIndex = $this->patternIndex(
            $this->lookup([self::row(1, 'a/*')], true),
            $this->rulesCache($saved)
        );

        $built = $patternIndex->load(3, RedirectMatcherInterface::STAGE_NOT_FOUND, true);

        $this->assertSame(
            [RedirectRules::GENERATION_KEY, 'mageos_redirect_index_3_not_found_cs'],
            array_keys($saved)
        );
        $this->assertSame($built, (new Json())->unserialize($saved['mageos_redirect_index_3_not_found_cs']));
        $this->assertSame(PatternIndex::FORMAT, $built['format']);

        $patternIndex->load(3, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $this->assertArrayHasKey('mageos_redirect_index_3_always_ci', $saved);
    }

    public function testACachedIndexCostsNoQuery(): void
    {
        $cached = $this->index([self::row(1, 'a/*')], true)->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $cache  = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturn((new Json())->serialize($cached));
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->never())->method('findPatterns');
        $lookup->expects($this->never())->method('hasExactRules');

        $loaded = $this->patternIndex($lookup, $cache)->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame($cached, $loaded);
    }

    /**
     * @dataProvider unusableEntries
     * @param string $cached
     */
    #[DataProvider('unusableEntries')]
    public function testAnEntryInAnotherLayoutIsRebuilt(string $cached): void
    {
        $cache = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturn($cached);

        $index = $this->patternIndex($this->lookup([self::row(1, 'a/*')], true), $cache)
            ->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame(PatternIndex::FORMAT, $index['format']);
        $this->assertSame([1], array_column($index['patterns'], 'redirect_id'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableEntries(): array
    {
        return [
            'older format' => ['{"format":0,"exact":false,"patterns":[],"groups":[],"leading":[]}'],
            'the format before priorities' => ['{"format":2,"exact":false,"patterns":[],"groups":[],"leading":[]}'],
            'no format'    => ['{"exact":false}'],
            'not an array' => ['"x"'],
            'empty'        => [''],
        ];
    }

    public function testGetReadsTheCacheOncePerRequestAndAgainAfterAReset(): void
    {
        $saved        = [];
        $indexLoads   = [];
        $patternIndex = $this->patternIndex($this->lookup([], false), $this->rulesCache($saved, $indexLoads));

        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $patternIndex->_resetState();
        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertCount(2, $indexLoads);
    }

    public function testGetKeepsOneEntryPerStoreViewStageAndCaseSetting(): void
    {
        $saved        = [];
        $indexLoads   = [];
        $patternIndex = $this->patternIndex($this->lookup([], false), $this->rulesCache($saved, $indexLoads));

        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, true);
        $patternIndex->get(2, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $patternIndex->get(2, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertCount(3, $indexLoads);
    }

    public function testLoadNeverRemembers(): void
    {
        $saved        = [];
        $indexLoads   = [];
        $patternIndex = $this->patternIndex($this->lookup([], false), $this->rulesCache($saved, $indexLoads));

        $patternIndex->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $patternIndex->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertCount(2, $indexLoads);
    }

    /**
     * A rule change that lands while the index is being built cleans the cache and writes a new
     * generation token; the build, which read the database before it, must not save its entry after
     * the clean (§6.13).
     */
    public function testAnEntryBuiltAcrossAGenerationChangeIsNotSaved(): void
    {
        $saved  = [];
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findPatterns')->willReturnCallback(
            static function () use (&$saved): array {
                // The change's clean and fresh token, between the build's reads.
                $saved[RedirectRules::GENERATION_KEY] = 'written-by-the-clean';

                return [self::row(1, 'a/*')];
            }
        );
        $lookup->method('hasExactRules')->willReturn(false);
        $patternIndex = $this->patternIndex($lookup, $this->rulesCache($saved));

        $built = $patternIndex->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame([1], array_column($built['patterns'], 'redirect_id'), 'The caller still gets its index.');
        $this->assertArrayNotHasKey('mageos_redirect_index_1_always_ci', $saved);
    }

    public function testTheTokenIsReadBeforeTheDatabaseAndWrittenFirstWhenThereIsNone(): void
    {
        /** @var list<string> $order */
        $order = [];
        /** @var array<string, string> $saved */
        $saved  = [];
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findPatterns')->willReturnCallback(static function () use (&$order): array {
            $order[] = 'database';

            return [];
        });
        $lookup->method('hasExactRules')->willReturn(false);
        $cache = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturnCallback(
            static function (string $key) use (&$saved, &$order): string|false {
                $order[] = 'load ' . $key;

                return $saved[$key] ?? false;
            }
        );
        $cache->method('save')->willReturnCallback(
            static function (string $data, string $key) use (&$saved, &$order): bool {
                $order[] = 'save ' . $key;
                $saved[$key] = $data;

                return true;
            }
        );

        $this->patternIndex($lookup, $cache)->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame([
            'load mageos_redirect_index_1_always_ci',
            'load ' . RedirectRules::GENERATION_KEY,
            'save ' . RedirectRules::GENERATION_KEY,
            'database',
            'load ' . RedirectRules::GENERATION_KEY,
            'save mageos_redirect_index_1_always_ci',
        ], $order);
    }

    public function testAFreshTokenIsSixteenHexCharacters(): void
    {
        $saved = [];

        $this->patternIndex($this->lookup([], false), $this->rulesCache($saved))
            ->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $saved[RedirectRules::GENERATION_KEY]);
    }

    public function testARuleSeenTwiceDoesNotStopTheRulesAfterItBeingIndexed(): void
    {
        $index = $this->index([
            self::row(1, 'a/*', ['store_id' => 0]),
            self::row(1, 'a/*', ['store_id' => 1]),
            self::row(2, 'b/*', ['store_id' => 0]),
        ])->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame([1, 2], array_column($index['patterns'], 'redirect_id'));
        $this->assertSame(['a' => [0], 'b' => [1]], $index['groups']);
    }

    public function testAnIndexThatCouldNotBeSerialisedIsStillReturnedAndSavesAnEntryReadAsAMiss(): void
    {
        $saved      = [];
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturn(false);
        $patternIndex = new PatternIndex(
            $this->rulesCache($saved),
            $this->lookup([self::row(1, 'a/*')], false),
            new Pattern(),
            new PathNormaliser(),
            $serializer
        );

        $index = $patternIndex->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame([1], array_column($index['patterns'], 'redirect_id'));
        $this->assertSame('', $saved['mageos_redirect_index_1_always_ci']);
    }

    /**
     * The merged groups come back in precedence order, each rule once, whatever order the entry
     * lists them in.
     */
    public function testCandidatesAreMergedInPositionOrderWithoutRepeats(): void
    {
        $patternIndex = $this->index([self::row(10, 'x/*'), self::row(11, 'x/*'), self::row(12, 'x/*')]);
        $index        = $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);
        $this->assertSame([10, 11, 12], array_column($index['patterns'], 'redirect_id'));
        // An entry laid out otherwise than a build lays it out: out of order, with overlaps.
        $index['groups']  = ['x' => [2, 1]];
        $index['leading'] = [0, 1];

        $this->assertSame(
            [10, 11, 12],
            array_column($patternIndex->candidates($index, 'x/y', false), 'redirect_id')
        );
    }

    public function testAnExistingTokenIsKeptNotRewritten(): void
    {
        $saved = [RedirectRules::GENERATION_KEY => 'from-the-last-clean'];

        $this->patternIndex($this->lookup([], false), $this->rulesCache($saved))
            ->load(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $this->assertSame('from-the-last-clean', $saved[RedirectRules::GENERATION_KEY]);
        $this->assertArrayHasKey('mageos_redirect_index_1_always_ci', $saved);
    }

    public function testAfterAResetItHoldsNothing(): void
    {
        $patternIndex = $this->index([self::row(1, 'a/*')]);
        $patternIndex->get(1, RedirectMatcherInterface::STAGE_ALWAYS, false);

        $patternIndex->_resetState();

        $memo = new \ReflectionProperty(PatternIndex::class, 'memo');
        $this->assertSame([], $memo->getValue($patternIndex));
    }

    /**
     * A rule row as Lookup returns it.
     *
     * @param int $id
     * @param string $path
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function row(int $id, string $path, array $overrides = []): array
    {
        return $overrides + [
            'redirect_id'      => $id,
            'request_path'     => $path,
            'target_type'      => 'url',
            'target_path'      => 'target-' . $id,
            'target_entity_id' => null,
            'redirect_type'    => 301,
            'source'           => 'manual',
            'sort_order'       => 0,
            'store_id'         => 1,
        ];
    }

    /**
     * An index over the given pattern rows, with an empty cache.
     *
     * @param array<int, array<string, mixed>> $patterns
     * @param bool $exact
     * @return PatternIndex
     */
    private function index(array $patterns, bool $exact = false): PatternIndex
    {
        return $this->patternIndex($this->lookup($patterns, $exact), $this->emptyCache());
    }

    /**
     * A Lookup stub returning the given pattern rows.
     *
     * @param array<int, array<string, mixed>> $patterns
     * @param bool $exact
     * @return Lookup
     */
    private function lookup(array $patterns, bool $exact): Lookup
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('findPatterns')->willReturn($patterns);
        $lookup->method('hasExactRules')->willReturn($exact);

        return $lookup;
    }

    /**
     * A rule cache that never has an index entry, but keeps what is saved under the generation key
     * (the token), and everything saved in `$saved`.
     *
     * @return RedirectRules
     */
    private function emptyCache(): RedirectRules
    {
        $saved = [];

        return $this->rulesCache($saved);
    }

    /**
     * A rule cache that never has an index entry, remembering saves in `$saved` and reading the
     * generation token back from it; the index entries it was asked for are listed in `$indexLoads`.
     *
     * @param array<string, string> $saved
     * @param string[] $indexLoads
     * @return RedirectRules
     */
    private function rulesCache(array &$saved, array &$indexLoads = []): RedirectRules
    {
        $cache = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturnCallback(
            static function (string $key) use (&$saved, &$indexLoads): string|false {
                if ($key === RedirectRules::GENERATION_KEY) {
                    return $saved[$key] ?? false;
                }
                $indexLoads[] = $key;

                return false;
            }
        );
        $cache->method('save')->willReturnCallback(
            static function (string $data, string $key) use (&$saved): bool {
                $saved[$key] = $data;

                return true;
            }
        );

        return $cache;
    }

    /**
     * @param Lookup $lookup
     * @param RedirectRules $cache
     * @return PatternIndex
     */
    private function patternIndex(Lookup $lookup, RedirectRules $cache): PatternIndex
    {
        return new PatternIndex($cache, $lookup, new Pattern(), new PathNormaliser(), new Json());
    }
}

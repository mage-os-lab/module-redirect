<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Cache;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Cache\PagePurger;
use MageOS\Redirect\Model\Cache\RewriteEntities;
use MageOS\Redirect\Model\Cache\TagCleaner;
use MageOS\Redirect\Model\RulesChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The page cache answers before any router runs, so a page cached before an always-apply rule
 * appeared over its URL keeps being served instead of the redirect — unless it is purged. Purging
 * more than that costs a Varnish ban per change for nothing.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class PagePurgerTest extends TestCase
{
    /**
     * The tags of every purge, in order.
     *
     * @var array<int, string[]>
     */
    private array $purged = [];

    /**
     * Every exact lookup, as [paths, store view].
     *
     * @var array<int, array{0: string[], 1: int}>
     */
    private array $exactLookups = [];

    /**
     * Every prefix lookup, as [prefix, store views, limit].
     *
     * @var array<int, array{0: string, 1: int[], 2: int}>
     */
    private array $prefixLookups = [];

    protected function setUp(): void
    {
        $this->purged        = [];
        $this->exactLookups  = [];
        $this->prefixLookups = [];
    }

    public function testANewAlwaysApplyRulePurgesThePageServedAtItsPath(): void
    {
        $this->purger(['old-product.html@1' => [['product', 5]]])
            ->purge($this->change(null, self::state()));

        $this->assertSame([[['old-product.html'], 1]], $this->exactLookups);
        $this->assertSame([['cat_p_5']], $this->purged);
    }

    public function testAllStoreViewsMeansEachStorefrontStoreView(): void
    {
        $this->purger([
            'old-product.html@1' => [['product', 5]],
            'old-product.html@2' => [['category', 8]],
        ])->purge($this->change(null, self::state(['store_ids' => [0]])));

        $this->assertSame([[['old-product.html'], 1], [['old-product.html'], 2]], $this->exactLookups);
        $this->assertSame([['cat_p_5', 'cat_c_8']], $this->purged);
    }

    public function testEachEntityTypeIsPurgedByItsOwnTag(): void
    {
        $this->purger(['a@1' => [['product', 1], ['category', 2], ['cms-page', 3], ['custom', 4]]])
            ->purge($this->change(null, self::state(['request_path' => 'a'])));

        $this->assertSame([['cat_p_1', 'cat_c_2', 'cms_p_3']], $this->purged);
    }

    /**
     * @dataProvider nothingNewlyRedirected
     * @param mixed[]|null $before
     * @param mixed[]|null $after
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState|null $after
     */
    #[DataProvider('nothingNewlyRedirected')]
    public function testAChangeThatRedirectsNothingNewPurgesNothing(?array $before, ?array $after): void
    {
        $this->purger(['old-product.html@1' => [['product', 5]]])->purge($this->change($before, $after));

        $this->assertSame([], $this->exactLookups, 'Nothing needed looking up.');
        $this->assertSame([], $this->purged);
    }

    /**
     * @return mixed[]
     * @phpstan-return array<string, array{0: RuleState|null, 1: RuleState|null}>
     */
    public static function nothingNewlyRedirected(): array
    {
        return [
            'not-found-only rule created (404s are never cached)' => [
                null,
                self::state(['not_found_only' => true]),
            ],
            'inactive rule created'                               => [null, self::state(['is_active' => false])],
            'rule deleted'                                        => [self::state(), null],
            'rule deactivated'                                    => [
                self::state(),
                self::state(['is_active' => false]),
            ],
            'only the target or comment changed'                  => [self::state(), self::state()],
            'a store view removed'                                => [
                self::state(['store_ids' => [1, 2]]),
                self::state(['store_ids' => [1]]),
            ],
            'all store views already, one named now'              => [
                self::state(['store_ids' => [0]]),
                self::state(['store_ids' => [2]]),
            ],
        ];
    }

    /**
     * @dataProvider newlyRedirected
     * @param mixed[]|null $before
     * @param mixed[] $after
     * @param array<int, array{0: string[], 1: int}> $lookups
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState $after
     */
    #[DataProvider('newlyRedirected')]
    public function testOnlyTheNewlyRedirectedPathAndStoreViewsAreLookedUp(
        ?array $before,
        array $after,
        array $lookups
    ): void {
        $this->purger([])->purge($this->change($before, $after));

        $this->assertSame($lookups, $this->exactLookups);
    }

    /**
     * @return mixed[]
     * @phpstan-return array<string, array{0: RuleState|null, 1: RuleState, 2: array<int, array{0: string[], 1: int}>}>
     */
    public static function newlyRedirected(): array
    {
        return [
            'activated'                         => [
                self::state(['is_active' => false]),
                self::state(),
                [[['old-product.html'], 1]],
            ],
            'switched from not-found-only'      => [
                self::state(['not_found_only' => true]),
                self::state(),
                [[['old-product.html'], 1]],
            ],
            'moved to another path'             => [
                self::state(['request_path' => 'older.html', 'store_ids' => [1, 2]]),
                self::state(['store_ids' => [1, 2]]),
                [[['old-product.html'], 1], [['old-product.html'], 2]],
            ],
            'a store view added'                => [
                self::state(['store_ids' => [1]]),
                self::state(['store_ids' => [1, 2]]),
                [[['old-product.html'], 2]],
            ],
            'widened from one store view to all' => [
                self::state(['store_ids' => [2]]),
                self::state(['store_ids' => [0]]),
                [[['old-product.html'], 1]],
            ],
        ];
    }

    public function testAQueryRuleIsLookedUpWithoutItsQuery(): void
    {
        $this->purger(['old-product.html@1' => [['product', 5]]])
            ->purge($this->change(null, self::state(['request_path' => 'old-product.html?colour=red'])));

        $this->assertSame([[['old-product.html'], 1]], $this->exactLookups);
        $this->assertSame([['cat_p_5']], $this->purged);
    }

    public function testExactPathsAreLookedUpOncePerStoreView(): void
    {
        $this->purger([])->purge(new RulesChange([
            ['redirect_id' => 1, 'before' => null, 'after' => self::state(['request_path' => 'a'])],
            ['redirect_id' => 2, 'before' => null, 'after' => self::state(['request_path' => 'b'])],
            ['redirect_id' => 3, 'before' => null, 'after' => self::state(['request_path' => 'a'])],
        ]));

        $this->assertSame([[['a', 'b'], 1]], $this->exactLookups);
    }

    public function testAPatternPurgesThePagesUnderItsLiteralPrefix(): void
    {
        $this->purger([], ['old-cat/' => [['category', 3], ['product', 5]]])->purge($this->change(
            null,
            self::state(['request_path' => 'old-cat/*', 'is_wildcard' => true, 'literal_prefix' => 'old-cat/'])
        ));

        $this->assertSame([['old-cat/', [1], PagePurger::ENTITY_CAP + 1]], $this->prefixLookups);
        $this->assertSame([['cat_c_3', 'cat_p_5']], $this->purged);
    }

    public function testAnEntityFoundTwiceIsPurgedOnce(): void
    {
        $this->purger(['old-cat/a.html@1' => [['product', 5]]], ['old-cat/' => [['product', 5]]])
            ->purge(new RulesChange([
                ['redirect_id' => 1, 'before' => null, 'after' => self::state(['request_path' => 'old-cat/a.html'])],
                [
                    'redirect_id' => 2,
                    'before'      => null,
                    'after'       => self::state([
                        'request_path'   => 'old-cat/*',
                        'is_wildcard'    => true,
                        'literal_prefix' => 'old-cat/',
                    ]),
                ],
            ]));

        $this->assertSame([['cat_p_5']], $this->purged);
    }

    public function testAPatternBeyondTheCapPurgesTheCapAndSaysSoInTheLogAndInbox(): void
    {
        $found = [];
        for ($id = 1; $id <= PagePurger::ENTITY_CAP + 1; $id++) {
            $found[] = ['product', $id];
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('cover more than 500'), ['patterns' => ['old/*']]);
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())
            ->method('addNotice')
            ->with(
                $this->stringContains('not cleared'),
                $this->logicalAnd($this->stringContains('old/*'), $this->stringContains('Cache Management'))
            );

        $this->purger([], ['old/' => $found], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => 'old/*', 'is_wildcard' => true, 'literal_prefix' => 'old/'])
        ));

        $this->assertCount(1, $this->purged);
        $this->assertCount(PagePurger::ENTITY_CAP, $this->purged[0]);
        $this->assertNotContains('cat_p_' . (PagePurger::ENTITY_CAP + 1), $this->purged[0]);
    }

    public function testAPatternWithinTheCapRaisesNoNotice(): void
    {
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->never())->method('addNotice');

        $this->purger([], ['old-cat/' => [['category', 3]]], $notifier)->purge($this->change(
            null,
            self::state(['request_path' => 'old-cat/*', 'is_wildcard' => true, 'literal_prefix' => 'old-cat/'])
        ));

        $this->assertSame([['cat_c_3']], $this->purged);
    }

    public function testAnInboxFailureIsLoggedAndTheRulesStillSaved(): void
    {
        $found = [];
        for ($id = 1; $id <= PagePurger::ENTITY_CAP + 1; $id++) {
            $found[] = ['product', $id];
        }
        $notifier = $this->createStub(NotifierInterface::class);
        $notifier->method('addNotice')->willThrowException(new LocalizedException(__('inbox unavailable')));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('inbox unavailable'));

        $this->purger([], ['old/' => $found], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => 'old/*', 'is_wildcard' => true, 'literal_prefix' => 'old/'])
        ));

        $this->assertCount(1, $this->purged);
    }

    /**
     * `*.php` or `*\/old` has nothing to look pages up by, so every page would match: an arbitrary
     * 500 of them is no purge. It purges nothing and says so at once (PLAN-I §6.5).
     *
     * @dataProvider patternsWithoutALiteralStart
     * @param string $path
     * @param string $prefix
     */
    #[DataProvider('patternsWithoutALiteralStart')]
    public function testAPatternWithAnEmptyLiteralPrefixPurgesNothingAndRaisesTheNoticeAtOnce(
        string $path,
        string $prefix
    ): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('start with a "*"'), ['patterns' => [$path]]);
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())
            ->method('addNotice')
            ->with(
                $this->stringContains('not cleared'),
                $this->logicalAnd($this->stringContains($path), $this->stringContains('Cache Management'))
            );

        $this->purger([], ['' => [['product', 1], ['product', 2]]], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => $path, 'is_wildcard' => true, 'literal_prefix' => $prefix])
        ));

        $this->assertSame([], $this->prefixLookups, 'No search was made.');
        $this->assertSame([], $this->purged);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function patternsWithoutALiteralStart(): array
    {
        return [
            'an extension'          => ['*.php', ''],
            'a suffix'              => ['*/old', ''],
            'only a query literal'  => ['*?x=1', ''],
        ];
    }

    public function testAPatternWithALiteralStartBesideOneWithoutStillPurgesTheFirst(): void
    {
        $this->purger([], ['old-cat/' => [['category', 3]]])->purge(new RulesChange([
            [
                'redirect_id' => 1,
                'before'      => null,
                'after'       => self::state([
                    'request_path'   => '*.php',
                    'is_wildcard'    => true,
                    'literal_prefix' => '',
                ]),
            ],
            [
                'redirect_id' => 2,
                'before'      => null,
                'after'       => self::state([
                    'request_path'   => 'old-cat/*',
                    'is_wildcard'    => true,
                    'literal_prefix' => 'old-cat/',
                ]),
            ],
        ]));

        $this->assertSame([['old-cat/', [1], PagePurger::ENTITY_CAP + 1]], $this->prefixLookups);
        $this->assertSame([['cat_c_3']], $this->purged);
    }

    public function testAnEntryThatRedirectsNothingNewDoesNotStopTheEntriesAfterIt(): void
    {
        $this->purger(['old-product.html@1' => [['product', 5]]])->purge(new RulesChange([
            ['redirect_id' => 1, 'before' => self::state(), 'after' => null],
            ['redirect_id' => 2, 'before' => null, 'after' => self::state()],
        ]));

        $this->assertSame([[['old-product.html'], 1]], $this->exactLookups);
        $this->assertSame([['cat_p_5']], $this->purged);
    }

    public function testAnUnchangedPatternIsNotLookedUpAgain(): void
    {
        $state = self::state(['request_path' => 'old-cat/*', 'is_wildcard' => true, 'literal_prefix' => 'old-cat/']);

        $this->purger([], ['old-cat/' => [['category', 3]]])->purge($this->change($state, $state));

        $this->assertSame([], $this->prefixLookups);
        $this->assertSame([], $this->purged);
    }

    public function testNumericPathsAreLookedUpAsStrings(): void
    {
        $this->purger([])->purge($this->change(null, self::state(['request_path' => '2024'])));

        $this->assertSame([[['2024'], 1]], $this->exactLookups);
    }

    public function testExactlyTheCapOfEntitiesIsNotCappedAndRaisesNothing(): void
    {
        $found = [];
        for ($id = 1; $id <= PagePurger::ENTITY_CAP; $id++) {
            $found[] = ['product', $id];
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->never())->method('addNotice');

        $this->purger([], ['old/' => $found], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => 'old/*', 'is_wildcard' => true, 'literal_prefix' => 'old/'])
        ));

        $this->assertCount(1, $this->purged);
        $this->assertCount(PagePurger::ENTITY_CAP, $this->purged[0]);
    }

    public function testEntitiesFoundByDifferentRulesAreAllPurged(): void
    {
        $this->purger(['a.html@1' => [['product', 5]]], ['x/' => [['category', 3]], 'y/' => [['cms-page', 7]]])
            ->purge(new RulesChange([
                ['redirect_id' => 1, 'before' => null, 'after' => self::state(['request_path' => 'a.html'])],
                [
                    'redirect_id' => 2,
                    'before'      => null,
                    'after'       => self::state(
                        ['request_path' => 'x/*', 'is_wildcard' => true, 'literal_prefix' => 'x/']
                    ),
                ],
                [
                    'redirect_id' => 3,
                    'before'      => null,
                    'after'       => self::state(
                        ['request_path' => 'y/*', 'is_wildcard' => true, 'literal_prefix' => 'y/']
                    ),
                ],
            ]));

        $this->assertSame([['cat_p_5', 'cat_c_3', 'cms_p_7']], $this->purged);
    }

    public function testAPatternGainingAStoreViewLooksUpOnlyTheNewOneAsAList(): void
    {
        $before = self::state(['request_path' => 'x/*', 'is_wildcard' => true, 'literal_prefix' => 'x/']);
        $after  = $before;
        $after['store_ids'] = [1, 2];

        $this->purger([])->purge($this->change($before, $after));

        $this->assertSame([['x/', [2], PagePurger::ENTITY_CAP + 1]], $this->prefixLookups);
    }

    public function testAPatternsStoreViewsAreDeduplicatedAndSorted(): void
    {
        $this->purger([])->purge($this->change(
            null,
            self::state([
                'request_path'   => 'x/*',
                'is_wildcard'    => true,
                'literal_prefix' => 'x/',
                'store_ids'      => [2, 2, 1],
            ])
        ));

        $this->assertSame([['x/', [1, 2], PagePurger::ENTITY_CAP + 1]], $this->prefixLookups);
    }

    public function testAllStoreViewsExpandsToStoreIdsAsIntegers(): void
    {
        $this->purger([])->purge($this->change(
            null,
            self::state(['request_path' => 'x/*', 'is_wildcard' => true, 'literal_prefix' => 'x/', 'store_ids' => [0]])
        ));

        $this->assertSame([['x/', [1, 2], PagePurger::ENTITY_CAP + 1]], $this->prefixLookups);
    }

    public function testStoreIdsHeldAsStringsAreStillRecognisedAsAllStoreViews(): void
    {
        $after = array_merge(
            self::state(['request_path' => 'a.html']),
            ['store_ids' => $this->storeIdsAsTheDatabaseGivesThem()]
        );

        $this->purger([])->purge(new RulesChange([['redirect_id' => 1, 'before' => null, 'after' => $after]]));

        $this->assertSame([[['a.html'], 1], [['a.html'], 2]], $this->exactLookups);
    }

    public function testTheCapNoticeSaysExactlyWhichRulesAndHowManyPagesWereCleared(): void
    {
        $found = [];
        for ($id = 1; $id <= PagePurger::ENTITY_CAP + 1; $id++) {
            $found[] = ['product', $id];
        }
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'MageOS_Redirect: 1 redirect pattern(s) cover more than 500 cached pages each; only 500 of each '
            . 'were purged from the page cache.',
            ['patterns' => ['old/*']]
        );
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addNotice')->with(
            'Some cached pages were not cleared for new redirects',
            'The redirect rules old/* each cover more than 500 product, category and CMS pages, so only '
            . '500 of each were cleared from the page cache. The others start redirecting by themselves '
            . 'when their cached copy expires. To redirect them now, refresh Page Cache under System > '
            . 'Cache Management.'
        );

        $this->purger([], ['old/' => $found], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => 'old/*', 'is_wildcard' => true, 'literal_prefix' => 'old/'])
        ));
    }

    public function testTheNoLiteralStartNoticeSaysExactlyWhichRulesWereNotPurged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'MageOS_Redirect: 1 redirect pattern(s) start with a "*", so no cached page could be looked up '
            . 'for them and none was purged from the page cache.',
            ['patterns' => ['*.php']]
        );
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addNotice')->with(
            'Some cached pages were not cleared for new redirects',
            'The redirect rules *.php start with a wildcard, so no cached page could be found for them and none '
            . 'was cleared from the page cache. Their pages start redirecting by themselves when their '
            . 'cached copy expires. To redirect them now, refresh Page Cache under System > Cache '
            . 'Management.'
        );

        $this->purger([], [], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => '*.php', 'is_wildcard' => true, 'literal_prefix' => ''])
        ));
    }

    /**
     * @dataProvider patternCounts
     * @param int $count
     * @param string $named
     */
    #[DataProvider('patternCounts')]
    public function testTheNoticeListsFiveRulesByNameAndCountsTheRest(int $count, string $named): void
    {
        $changes = [];
        for ($id = 1; $id <= $count; $id++) {
            $changes[] = [
                'redirect_id' => $id,
                'before'      => null,
                'after'       => self::state(
                    ['request_path' => '*r' . $id, 'is_wildcard' => true, 'literal_prefix' => '']
                ),
            ];
        }
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects($this->once())->method('addNotice')->with(
            $this->anything(),
            $this->stringStartsWith('The redirect rules ' . $named . ' start with a wildcard,')
        );

        $this->purger([], [], $notifier)->purge(new RulesChange($changes));
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function patternCounts(): array
    {
        return [
            'five, all named'      => [5, '*r1, *r2, *r3, *r4, *r5'],
            'six, one more'        => [6, '*r1, *r2, *r3, *r4, *r5 and 1 more'],
            'seven, two more'      => [7, '*r1, *r2, *r3, *r4, *r5 and 2 more'],
        ];
    }

    public function testTheInboxFailureIsLoggedWithItsExactMessageAndTheException(): void
    {
        $found = [];
        for ($id = 1; $id <= PagePurger::ENTITY_CAP + 1; $id++) {
            $found[] = ['product', $id];
        }
        $failure  = new LocalizedException(__('inbox unavailable'));
        $notifier = $this->createStub(NotifierInterface::class);
        $notifier->method('addNotice')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'MageOS_Redirect: could not add the page cache notice to the admin inbox: inbox unavailable',
            ['exception' => $failure]
        );

        $this->purger([], ['old/' => $found], $notifier, $logger)->purge($this->change(
            null,
            self::state(['request_path' => 'old/*', 'is_wildcard' => true, 'literal_prefix' => 'old/'])
        ));
    }

    /**
     * A purger over store views 1 and 2, whose lookups answer from the given tables.
     *
     * @param array<string, array<int, array{0: string, 1: int}>> $byPath `path@store` => [type, id] pairs
     * @param array<string, array<int, array{0: string, 1: int}>> $byPrefix prefix => [type, id] pairs
     * @param NotifierInterface|null $notifier
     * @param LoggerInterface|null $logger
     * @return PagePurger
     */
    private function purger(
        array $byPath,
        array $byPrefix = [],
        ?NotifierInterface $notifier = null,
        ?LoggerInterface $logger = null
    ): PagePurger {
        $stores = [];
        foreach ([1, 2] as $storeId) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn((string) $storeId);
            $stores[$storeId] = $store;
        }
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $entities = $this->createStub(RewriteEntities::class);
        $entities->method('forPaths')->willReturnCallback(
            function (array $paths, int $storeId) use ($byPath): array {
                $this->exactLookups[] = [$paths, $storeId];
                $found = [];
                foreach ($paths as $path) {
                    $found[] = $byPath[$path . '@' . $storeId] ?? [];
                }
                return self::keyed(array_merge([], ...$found));
            }
        );
        $entities->method('forPrefix')->willReturnCallback(
            function (string $prefix, array $storeIds, int $limit) use ($byPrefix): array {
                $this->prefixLookups[] = [$prefix, $storeIds, $limit];
                return self::keyed(\array_slice($byPrefix[$prefix] ?? [], 0, $limit));
            }
        );
        $cleaner = $this->createStub(TagCleaner::class);
        $cleaner->method('clean')->willReturnCallback(function (array $tags): void {
            $this->purged[] = $tags;
        });

        return new PagePurger(
            $storeManager,
            $entities,
            $cleaner,
            $notifier ?? $this->createStub(NotifierInterface::class),
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * "All store views" as a driver that doesn't convert column types holds it: a string.
     *
     * @return mixed
     */
    private function storeIdsAsTheDatabaseGivesThem(): mixed
    {
        return ['0'];
    }

    /**
     * Entities as RewriteEntities returns them.
     *
     * @param array<int, array{0: string, 1: int}> $pairs
     * @return array<string, array{type: string, id: int}>
     */
    private static function keyed(array $pairs): array
    {
        $entities = [];
        foreach ($pairs as [$type, $id]) {
            $entities[$type . '/' . $id] = ['type' => $type, 'id' => $id];
        }

        return $entities;
    }

    /**
     * @param mixed[]|null $before
     * @param mixed[]|null $after
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState|null $after
     * @return RulesChange
     */
    private function change(?array $before, ?array $after): RulesChange
    {
        return new RulesChange([['redirect_id' => 1, 'before' => $before, 'after' => $after]]);
    }

    /**
     * An active always-apply exact rule for old-product.html in store view 1, with overrides.
     *
     * @param mixed[] $overrides
     * @return mixed[]
     * @phpstan-return RuleState
     */
    private static function state(array $overrides = []): array
    {
        return [
            'request_path'   => (string) ($overrides['request_path'] ?? 'old-product.html'),
            'store_ids'      => array_map('intval', (array) ($overrides['store_ids'] ?? [1])),
            'is_wildcard'    => (bool) ($overrides['is_wildcard'] ?? false),
            'literal_prefix' => (string) ($overrides['literal_prefix'] ?? 'old-product.html'),
            'not_found_only' => (bool) ($overrides['not_found_only'] ?? false),
            'is_active'      => (bool) ($overrides['is_active'] ?? true),
        ];
    }
}

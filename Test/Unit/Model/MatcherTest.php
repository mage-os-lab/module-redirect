<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Automatic\Fallback;
use MageOS\Redirect\Model\Automatic\ProductRedirect;
use MageOS\Redirect\Model\Automatic\StoreRootCategory;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\MatchResult;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Pattern;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use MageOS\Redirect\Model\Target\QueryMerger;
use MageOS\Redirect\Model\Target\Resolver;
use MageOS\Redirect\Model\Target\SafeLocation;
use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The matcher's steps, against a database double that behaves like the real one: candidates are
 * compared case-insensitively (the collation), and a rule applies to its own store view and, when
 * linked to store 0, to every store view (PLAN-I §6.4; AC-4, AC-5, AC-8, AC-10, AC-11, AC-19, AC-20).
 *
 * Store view 1's base URL is https://shop.test/.
 */
class MatcherTest extends TestCase
{
    private const ALWAYS    = RedirectMatcherInterface::STAGE_ALWAYS;
    private const NOT_FOUND = RedirectMatcherInterface::STAGE_NOT_FOUND;

    /**
     * Setting overrides, by config path.
     *
     * @var array<string, string>
     */
    private array $settings = [];

    /**
     * Exact rule rows per stage ('always', 'not_found'), as the database holds them.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $exact = [];

    /**
     * Pattern rule rows per stage.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private array $patterns = [];

    /**
     * Entity paths by "type/id/store".
     *
     * @var array<string, string>
     */
    private array $entityPaths = [];

    /**
     * The store view's root category ID; 0 for none.
     *
     * @var int
     */
    private int $rootCategoryId = 0;

    public function testARuleAimedAtTheStoreViewsRootCategoryAnswersTheFallbackWithoutAWarning(): void
    {
        $this->rootCategoryId = 12;
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12,
        ])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $decision = $this->matcher(null, $throttle)->decide('gone.html', '', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/', $decision['result']?->getLocation());
        $this->assertSame(Matcher::OUTCOME_ENTITY_UNAVAILABLE, $decision['considered'][0]['outcome']);
    }

    public function testARealCategoryThatBecameUnavailableStillWarns(): void
    {
        $this->rootCategoryId = 2;
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12,
        ])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning');

        $this->matcher(null, $throttle)->match('gone.html', '', 1, self::NOT_FOUND);
    }

    public function testACategoryRewritePathThatIsAnAbsoluteUrlIsRefused(): void
    {
        $this->entityPaths['category/12/1'] = 'https://evil.example/x';
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', [
            'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12,
        ])];

        $decision = $this->matcher()->decide('old', '', 1, self::ALWAYS);

        $this->assertNull($decision['result']);
        $this->assertSame(Matcher::OUTCOME_UNSAFE_TARGET, $decision['considered'][0]['outcome']);
    }

    public function testAnAutomaticProductLocationThatIsAnAbsoluteUrlIsRefused(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, 'https://evil.example/x', true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);

        $this->assertNull($this->matcher(null, null, $productRedirect)->match('old.html', '', 1, self::NOT_FOUND));
    }

    public function testAnExactRuleRedirectsToItsTargetOnTheStoresHost(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(7, 'old-page', ['target_path' => '/new-page'])];

        $result = $this->matcher()->match('/old-page/', '', 1, self::ALWAYS);

        $this->assertInstanceOf(MatchResultInterface::class, $result);
        $this->assertSame(7, $result->getRedirectId());
        $this->assertSame(self::ALWAYS, $result->getStage());
        $this->assertSame(301, $result->getStatusCode());
        $this->assertSame('https://shop.test/new-page', $result->getLocation());
        $this->assertFalse($result->isAutomatic());
    }

    /**
     * @dataProvider statusCodes
     * @param int $statusCode
     */
    #[DataProvider('statusCodes')]
    public function testEachRedirectStatusCodeIsAnswered(int $statusCode): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['redirect_type' => $statusCode])];

        $this->assertSame($statusCode, $this->matcher()->match('old', '', 1, self::ALWAYS)?->getStatusCode());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function statusCodes(): array
    {
        return ['301 moved' => [301], '302 found' => [302], '307 temporary' => [307], '308 permanent' => [308]];
    }

    public function testGoneAnswersWithoutResolvingTheTarget(): void
    {
        $this->exact[self::NOT_FOUND] = [
            self::rule(4, 'retired', ['redirect_type' => 410, 'target_type' => 'product', 'target_entity_id' => 9]),
        ];
        $lookup = $this->lookup();
        $lookup->expects($this->never())->method('findEntityPath');

        $result = $this->matcher($lookup)->match('retired', '', 1, self::NOT_FOUND);

        $this->assertSame(410, $result?->getStatusCode());
        $this->assertNull($result->getLocation());
        $this->assertSame(4, $result->getRedirectId());
    }

    public function testAnAutomaticRuleSaysSo(): void
    {
        $this->exact[self::NOT_FOUND] = [self::rule(4, 'old-product.html', ['source' => 'auto'])];

        $this->assertTrue($this->matcher()->match('old-product.html', '', 1, self::NOT_FOUND)?->isAutomatic());
    }

    /**
     * Every rung of the exact ladder (AC-5), the winner returned last by the database.
     *
     * @dataProvider exactLadder
     * @param array<int, array<string, mixed>> $rows
     * @param string $path
     * @param string $query
     * @param int $winner
     */
    #[DataProvider('exactLadder')]
    public function testExactRulesAreRankedByTheLadder(array $rows, string $path, string $query, int $winner): void
    {
        $this->exact[self::ALWAYS] = $rows;
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';

        $this->assertSame($winner, $this->matcher()->match($path, $query, 1, self::ALWAYS)?->getRedirectId());
    }

    /**
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: string, 2: string, 3: int}>
     */
    public static function exactLadder(): array
    {
        return [
            'query-specific first, over store, priority and ID' => [
                [
                    self::rule(1, 'old'),
                    self::rule(2, 'old?a=1&b=2', ['store_id' => 0, 'source' => 'auto', 'sort_order' => 99]),
                ],
                'old', 'b=2&a=1', 2,
            ],
            'then the store view before all store views' => [
                [self::rule(1, 'old', ['store_id' => 0]), self::rule(2, 'old')],
                'old', '', 2,
            ],
            'store view over priority and ID' => [
                [self::rule(1, 'old', ['store_id' => 0]), self::rule(2, 'old', ['sort_order' => 50])],
                'old', '', 2,
            ],
            'then the lower priority number, whatever the ID' => [
                [self::rule(1, 'old', ['sort_order' => 5]), self::rule(2, 'old', ['sort_order' => 1])],
                'old', '', 2,
            ],
            'priority is not the source: an automatic rule with a lower number wins' => [
                [
                    self::rule(1, 'old', ['sort_order' => 5]),
                    self::rule(2, 'old', ['source' => 'auto', 'sort_order' => 1]),
                ],
                'old', '', 2,
            ],
            'the defaults: a manual rule (0) over an automatic one (10)' => [
                [self::rule(1, 'old', ['source' => 'auto', 'sort_order' => 10]), self::rule(2, 'old')],
                'old', '', 2,
            ],
            'the same priority, then the lowest ID, whatever the source' => [
                [
                    self::rule(3, 'old', ['source' => 'auto', 'sort_order' => 4]),
                    self::rule(2, 'old', ['sort_order' => 4]),
                ],
                'old', '', 2,
            ],
            'then the lowest ID' => [
                [self::rule(3, 'a b'), self::rule(2, 'a%20b')],
                'a%20b', '', 2,
            ],
        ];
    }

    /**
     * Every rung of the wildcard ladder, priority last before the ID: specificity still decides first.
     *
     * @dataProvider wildcardLadder
     * @param array<int, array<string, mixed>> $rows
     * @param string $path
     * @param int $winner
     */
    #[DataProvider('wildcardLadder')]
    public function testWildcardRulesAreRankedByTheLadder(array $rows, string $path, int $winner): void
    {
        $this->patterns[self::ALWAYS] = $rows;

        $this->assertSame($winner, $this->matcher()->match($path, '', 1, self::ALWAYS)?->getRedirectId());
    }

    /**
     * @return array<string, array{0: array<int, array<string, mixed>>, 1: string, 2: int}>
     */
    public static function wildcardLadder(): array
    {
        return [
            'the longest literal prefix beats any priority' => [
                [self::rule(1, 'blog/*', ['sort_order' => 0]), self::rule(2, 'blog/2024/*', ['sort_order' => 99])],
                'blog/2024/post', 2,
            ],
            'then the fewest stars, over priority' => [
                [self::rule(1, 'a/*/c*', ['sort_order' => 0]), self::rule(2, 'a/*', ['sort_order' => 99])],
                'a/x/cd', 2,
            ],
            'then the store view, over priority' => [
                [self::rule(1, 'blog/*', ['store_id' => 0]), self::rule(2, 'blog/*', ['sort_order' => 50])],
                'blog/post', 2,
            ],
            'then the lower priority number, whatever the ID' => [
                [self::rule(1, 'blog/*', ['sort_order' => 8]), self::rule(2, 'blog/*', ['sort_order' => 3])],
                'blog/post', 2,
            ],
            'an automatic pattern with a lower number beats a manual one' => [
                [self::rule(1, 'blog/*', ['sort_order' => 8]), self::rule(2, 'blog/*', ['source' => 'auto'])],
                'blog/post', 2,
            ],
            'the defaults: a manual pattern (0) over an automatic one (10)' => [
                [self::rule(1, 'blog/*', ['source' => 'auto', 'sort_order' => 10]), self::rule(2, 'blog/*')],
                'blog/post', 2,
            ],
            'then the lowest ID' => [
                [self::rule(4, 'blog/*', ['sort_order' => 2]), self::rule(3, 'blog/*', ['sort_order' => 2])],
                'blog/post', 3,
            ],
        ];
    }

    public function testAnAutomaticExactRuleStillBeatsAManualWildcardRule(): void
    {
        $this->exact[self::NOT_FOUND]    = [self::rule(1, 'blog/post', ['source' => 'auto', 'sort_order' => 10])];
        $this->patterns[self::NOT_FOUND] = [self::rule(2, 'blog/*', ['sort_order' => 0])];

        $this->assertSame(1, $this->matcher()->match('blog/post', '', 1, self::NOT_FOUND)?->getRedirectId());
    }

    public function testAnAnswerAndEveryConsideredRuleCarryTheirPriority(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', [
                'target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42, 'sort_order' => 3,
            ]),
            self::rule(2, 'old', ['sort_order' => 7]),
        ];

        $decision = $this->matcher()->decide('old', '', 1, self::ALWAYS);

        $this->assertSame([3, 7], array_column($decision['considered'], 'sort_order'));
    }

    public function testARuleForTheStoreViewAndAllStoreViewsIsConsideredOnce(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['store_id' => 0, 'target_type' => 'product', 'target_entity_id' => 5]),
            self::rule(1, 'old', ['target_type' => 'product', 'target_entity_id' => 5]),
        ];

        $decision = $this->matcher()->decide('old', '', 1, self::ALWAYS);

        $this->assertCount(1, $decision['considered']);
        $this->assertSame(1, $decision['considered'][0]['store_id']);
    }

    public function testARuleOfAnotherStoreViewNeverMatches(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['store_id' => 2])];

        $this->assertNull($this->matcher()->match('old', '', 1, self::ALWAYS));
    }

    /**
     * @dataProvider caseSettings
     * @param string $caseSensitive
     * @param string $requested
     * @param int|null $winner
     */
    #[DataProvider('caseSettings')]
    public function testCaseFollowsTheSetting(string $caseSensitive, string $requested, ?int $winner): void
    {
        $this->settings[Config::XML_PATH_CASE_SENSITIVE] = $caseSensitive;
        $this->exact[self::ALWAYS]    = [self::rule(1, 'Old-Page')];
        $this->patterns[self::ALWAYS] = [self::rule(2, 'Blog/*', ['target_path' => 'news/$1'])];

        $this->assertSame($winner, $this->matcher()->match($requested, '', 1, self::ALWAYS)?->getRedirectId());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int|null}>
     */
    public static function caseSettings(): array
    {
        return [
            'exact, insensitive'             => ['0', 'old-page', 1],
            'exact, sensitive, other case'   => ['1', 'old-page', null],
            'exact, sensitive, same case'    => ['1', 'Old-Page', 1],
            'pattern, insensitive'           => ['0', 'blog/post', 2],
            'pattern, sensitive, other case' => ['1', 'blog/post', null],
            'pattern, sensitive, same case'  => ['1', 'Blog/post', 2],
        ];
    }

    public function testACaseMismatchIsRecordedButNotLogged(): void
    {
        $this->settings[Config::XML_PATH_CASE_SENSITIVE] = '1';
        $this->exact[self::ALWAYS] = [self::rule(1, 'Old')];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $decision = $this->matcher(null, $throttle)->decide('old', '', 1, self::ALWAYS);

        $this->assertSame(Matcher::STATUS_NO_MATCH, $decision['status']);
        $this->assertSame(Matcher::OUTCOME_CASE_MISMATCH, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString('case-sensitive', $decision['considered'][0]['detail']);
    }

    public function testAPatternRedirectsWithItsCaptures(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(3, 'old-cat/*', ['target_path' => 'new-cat/$1'])];

        $result = $this->matcher()->match('old-cat/shoes/red', '', 1, self::ALWAYS);

        $this->assertSame(3, $result?->getRedirectId());
        $this->assertSame('https://shop.test/new-cat/shoes/red', $result->getLocation());
    }

    public function testTwoStarsCaptureLazily(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(3, 'a/*/b/*', ['target_path' => '$2/$1'])];

        $this->assertSame(
            'https://shop.test/y/b/z/x',
            $this->matcher()->match('a/x/b/y/b/z', '', 1, self::ALWAYS)?->getLocation()
        );
    }

    public function testCapturesAreMatchedDecodedAndSentEncoded(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(3, 'old/*', ['target_path' => 'new/$1'])];

        $this->assertSame(
            'https://shop.test/new/caf%C3%A9%20au%20lait',
            $this->matcher()->match('old/caf%C3%A9%20au%20lait', '', 1, self::ALWAYS)?->getLocation()
        );
    }

    public function testAnExactRuleBeatsAMoreSpecificPattern(): void
    {
        $this->exact[self::ALWAYS]    = [self::rule(1, 'blog/2024/post', ['target_path' => 'exact'])];
        $this->patterns[self::ALWAYS] = [self::rule(2, 'blog/2024/*', ['target_path' => 'pattern'])];

        $this->assertSame(1, $this->matcher()->match('blog/2024/post', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testTheBestPatternWins(): void
    {
        $this->patterns[self::ALWAYS] = [
            self::rule(1, 'blog/*', ['target_path' => 'general']),
            self::rule(2, 'blog/2024/*', ['target_path' => 'specific']),
            self::rule(3, '*', ['target_path' => 'anything']),
        ];

        $this->assertSame(2, $this->matcher()->match('blog/2024/post', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(1, $this->matcher()->match('blog/2023/post', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(3, $this->matcher()->match('shop/post', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testAQueryPatternNeedsAQuery(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS] = [self::rule(1, 'p?id=*', ['target_path' => 'product/$1'])];

        $this->assertNull($this->matcher()->match('p', '', 1, self::ALWAYS));
        $this->assertSame(
            'https://shop.test/product/42',
            $this->matcher()->match('p', 'id=42', 1, self::ALWAYS)?->getLocation()
        );
    }

    public function testWithOnlyPatternsTheExactLookupIsSkipped(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(1, 'blog/*', ['target_path' => 'news/$1'])];
        $lookup = $this->lookup();
        $lookup->expects($this->never())->method('findExact');

        $this->assertSame(1, $this->matcher($lookup)->match('blog/x', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testAnUnreachableEntityLetsTheNextRuleAnswerAndIsLogged(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42]),
            self::rule(2, 'old', ['store_id' => 0, 'target_path' => 'fallback']),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            $this->stringContains('target product 42'),
            $this->callback(static fn (array $context): bool => $context['outcome'] === 'entity_unavailable')
        );

        $result = $this->matcher(null, $throttle)->match('old', '', 1, self::ALWAYS);

        $this->assertSame(2, $result?->getRedirectId());
        $this->assertSame('https://shop.test/fallback', $result->getLocation());
    }

    /**
     * §6.8: an automatic rule whose category is unavailable answers with the fallback.
     *
     * @dataProvider unavailableCategoryFallbacks
     * @param array<string, string> $settings
     * @param int|null $status Null when the request is left to Magento's 404
     * @param string|null $location
     */
    #[DataProvider('unavailableCategoryFallbacks')]
    public function testAnAutomaticRuleWhoseCategoryIsUnavailableUsesTheFallback(
        array $settings,
        ?int $status,
        ?string $location
    ): void {
        $this->settings = $settings;
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source'           => 'auto',
            'target_type'      => 'category',
            'target_path'      => null,
            'target_entity_id' => 12,
            'redirect_type'    => 302,
        ])];

        $decision = $this->matcher()->decide('gone.html', '', 1, self::NOT_FOUND);

        $result = $decision['result'];
        $this->assertSame($status, $result?->getStatusCode());
        $this->assertSame($location, $result?->getLocation());
        if ($result !== null) {
            $this->assertSame(9, $result->getRedirectId());
            $this->assertTrue($result->isAutomatic());
        }
        $this->assertSame(Matcher::OUTCOME_ENTITY_UNAVAILABLE, $decision['considered'][0]['outcome']);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: int|null, 2: string|null}>
     */
    public static function unavailableCategoryFallbacks(): array
    {
        $fallback = Config::XML_PATH_AUTOMATIC_FALLBACK;

        return [
            'nothing configured: the home page' => [[], 302, 'https://shop.test/'],
            'home'                              => [[$fallback => 'home'], 302, 'https://shop.test/'],
            'gone'                              => [[$fallback => '410'], 410, null],
            'not found'                         => [[$fallback => '404'], null, null],
            'a custom path'                     => [
                [$fallback => 'url', Config::XML_PATH_AUTOMATIC_FALLBACK_URL => 'sale'],
                302,
                'https://shop.test/sale',
            ],
            'a custom address'                  => [
                [$fallback => 'url', Config::XML_PATH_AUTOMATIC_FALLBACK_URL => 'https://other.test/sale'],
                302,
                'https://other.test/sale',
            ],
            'a custom URL left empty'           => [[$fallback => 'url'], null, null],
        ];
    }

    public function testAnAutomaticFallbackKeepsTheRequestsQuery(): void
    {
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12,
        ])];

        $result = $this->matcher()->match('gone.html', 'a=1', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/?a=1', $result?->getLocation());
    }

    /**
     * The fallback's answer passes the same loop guard as a rule's: a custom fallback URL that is the
     * rule's own path would send the URL to itself, so the rule is skipped and logged for that reason
     * (not as "the fallback answers"), and the next matching rule answers.
     *
     * @dataProvider fallbackLoops
     * @param string $query
     * @param string $location The next rule's answer
     * @return void
     */
    #[DataProvider('fallbackLoops')]
    public function testAnAutomaticRuleWhoseFallbackWouldRedirectToItselfIsSkippedForTheNextRule(
        string $query,
        string $location
    ): void {
        $this->settings = [
            Config::XML_PATH_AUTOMATIC_FALLBACK     => 'url',
            Config::XML_PATH_AUTOMATIC_FALLBACK_URL => 'gone.html',
        ];
        $this->exact[self::NOT_FOUND] = [
            self::rule(9, 'gone.html', [
                'source'           => 'auto',
                'target_type'      => 'category',
                'target_path'      => null,
                'target_entity_id' => 12,
                'sort_order'       => 0,
            ]),
            self::rule(10, 'gone.html', ['target_path' => 'elsewhere', 'sort_order' => 10]),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            9,
            $this->stringContains('would redirect a URL to itself'),
            $this->callback(static fn (array $context): bool => $context['outcome'] === 'target_invalid')
        );

        $decision = $this->matcher(null, $throttle)->decide('/gone.html', $query, 1, self::NOT_FOUND);

        $this->assertSame(Matcher::OUTCOME_TARGET_INVALID, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString('fallback', $decision['considered'][0]['detail']);
        $this->assertSame(10, $decision['result']?->getRedirectId());
        $this->assertSame($location, $decision['result']->getLocation());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function fallbackLoops(): array
    {
        return [
            'no query'                  => ['', 'https://shop.test/elsewhere'],
            'the query carried over'    => ['a=1', 'https://shop.test/elsewhere?a=1'],
        ];
    }

    public function testAnAutomaticRuleWithAnInvalidTargetIsStillSkippedNotAnsweredByTheFallback(): void
    {
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'url', 'target_path' => ' ',
        ])];

        $this->assertNull($this->matcher()->match('gone.html', '', 1, self::NOT_FOUND));
    }

    public function testAManualRuleWhoseCategoryIsUnavailableIsNotAnsweredByTheFallback(): void
    {
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 12,
        ])];

        $this->assertNull($this->matcher()->match('gone.html', '', 1, self::NOT_FOUND));
    }

    public function testAManualRuleHoldingA303AnswersWithTheStoresHomePageWhateverItsTarget(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->exact[self::ALWAYS] = [
            self::rule(5, 'old', ['redirect_type' => 303, 'target_path' => 'https://elsewhere.test/page']),
        ];

        $result = $this->matcher()->match('old', '', 1, self::ALWAYS);

        $this->assertSame(303, $result?->getStatusCode());
        $this->assertSame('https://shop.test/', $result->getLocation());
        $this->assertSame(5, $result->getRedirectId());
        $this->assertFalse($result->isAutomatic());
    }

    public function testA303RulesTargetIsNeverReadSoAnUnreachableEntityDoesNotSkipIt(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(5, 'old', [
            'redirect_type' => 303, 'target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42,
        ])];
        $lookup = $this->lookup();
        $lookup->expects($this->never())->method('findEntityPath');
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $decision = $this->matcher($lookup, $throttle)->decide('old', '', 1, self::ALWAYS);

        $this->assertSame(303, $decision['result']?->getStatusCode());
        $this->assertSame(Matcher::OUTCOME_MATCHED, $decision['considered'][0]['outcome']);
    }

    public function testA303RuleKeepsTheRequestsQueryWhereTheStoreKeepsIt(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(5, 'old', ['redirect_type' => 303])];

        $this->assertSame(
            'https://shop.test/?a=1',
            $this->matcher()->match('old', 'a=1', 1, self::ALWAYS)?->getLocation()
        );
    }

    public function testA303OnAWildcardRuleAnswersTheHomePageToo(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS] = [self::rule(5, 'old/*', ['redirect_type' => 303, 'target_path' => 'new/$1'])];

        $result = $this->matcher()->match('old/page', '', 1, self::ALWAYS);

        $this->assertSame(303, $result?->getStatusCode());
        $this->assertSame('https://shop.test/', $result->getLocation());
    }

    public function testA303RuleOnTheHomePageWithAQueryIsSkippedBecauseItWouldRedirectToItself(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, '', ['redirect_type' => 303, 'sort_order' => 0]),
            self::rule(2, '', ['target_path' => 'elsewhere', 'sort_order' => 10]),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            $this->stringContains('would redirect a URL to itself'),
            $this->callback(static fn (array $context): bool => $context['outcome'] === 'target_invalid')
        );

        $decision = $this->matcher(null, $throttle)->decide('', 'utm_source=x', 1, self::ALWAYS);

        $this->assertSame(Matcher::OUTCOME_TARGET_INVALID, $decision['considered'][0]['outcome']);
        $this->assertSame(2, $decision['result']?->getRedirectId());
        $this->assertSame('https://shop.test/elsewhere?utm_source=x', $decision['result']->getLocation());
    }

    public function testAQuerySpecificRuleToTheHomePageWithKeepQueryOnIsSkippedAsALoop(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, '?utm_source=x', ['target_path' => '/'])];

        $decision = $this->matcher()->decide('', 'utm_source=x', 1, self::ALWAYS);

        $this->assertNull($decision['result']);
        $this->assertSame(Matcher::OUTCOME_TARGET_INVALID, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString('would redirect a URL to itself', $decision['considered'][0]['detail']);
    }

    public function testAQuerySpecificRuleToTheHomePageWithKeepQueryOffIsNotALoop(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->exact[self::ALWAYS] = [self::rule(1, '?utm_source=x', ['target_path' => '/'])];

        $result = $this->matcher()->match('', 'utm_source=x', 1, self::ALWAYS);

        $this->assertSame('https://shop.test/', $result?->getLocation());
    }

    public function testARuleThatMovesTheRequestToAnotherUrlIsNotALoopControl(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['target_path' => 'new'])];

        $result = $this->matcher()->match('old', 'utm_source=x', 1, self::ALWAYS);

        $this->assertSame('https://shop.test/new?utm_source=x', $result?->getLocation());
    }

    public function testAnAutomaticRuleHolding303IsInvalidAndLetsTheNextRuleAnswer(): void
    {
        $this->exact[self::NOT_FOUND] = [
            self::rule(1, 'gone.html', ['source' => 'auto', 'redirect_type' => 303, 'sort_order' => 0]),
            self::rule(2, 'gone.html', ['source' => 'auto', 'sort_order' => 10]),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            $this->stringContains('has the status code 303'),
            $this->callback(static fn (array $context): bool => $context['outcome'] === 'target_invalid')
        );

        $decision = $this->matcher(null, $throttle)->decide('gone.html', '', 1, self::NOT_FOUND);

        $this->assertSame(Matcher::OUTCOME_TARGET_INVALID, $decision['considered'][0]['outcome']);
        $this->assertSame(2, $decision['result']?->getRedirectId());
        $this->assertSame(301, $decision['result']->getStatusCode());
    }

    public function testManualRule303InTheNotFoundStageAnswersToo(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->exact[self::NOT_FOUND] = [self::rule(5, 'gone', ['redirect_type' => 303])];

        $result = $this->matcher()->match('gone', '', 1, self::NOT_FOUND);

        $this->assertSame([303, self::NOT_FOUND], [$result?->getStatusCode(), $result?->getStage()]);
    }

    public function testACategoryZeroRuleIsSkippedInAStoreWhoseRootIsZeroBecauseTheRootHasNoPage(): void
    {
        $this->rootCategoryId = 0;
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_type' => 'category', 'target_path' => null, 'target_entity_id' => 0]),
            self::rule(2, 'old', ['store_id' => 0, 'target_path' => 'next']),
        ];

        $decision = $this->matcher()->decide('old', '', 1, self::ALWAYS);

        $this->assertSame(Matcher::OUTCOME_ROOT_CATEGORY, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString(
            'which has no page to send a visitor to',
            $decision['considered'][0]['detail']
        );
        $this->assertSame(2, $decision['result']?->getRedirectId());
    }

    public function testACategoryZeroRuleDoesNotApplyInAStoreWithARealRoot(): void
    {
        $this->rootCategoryId = 2;
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_type' => 'category', 'target_path' => null, 'target_entity_id' => 0]),
        ];

        $decision = $this->matcher()->decide('old', '', 1, self::ALWAYS);

        $this->assertNull($decision['result']);
        $this->assertSame(Matcher::OUTCOME_ROOT_CATEGORY, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString(
            'applies only in stores whose root category is 0, and this store view\'s store has a root category',
            $decision['considered'][0]['detail']
        );
    }

    public function testAnAutomaticCategoryZeroRuleInAStoreWithARealRootRecordsTheRootCategoryReason(): void
    {
        $this->rootCategoryId = 2;
        $this->settings       = [Config::XML_PATH_AUTOMATIC_FALLBACK => 'home'];
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source'           => 'auto',
            'target_type'      => 'category',
            'target_path'      => null,
            'target_entity_id' => 0,
            'redirect_type'    => 302,
        ])];

        $decision = $this->matcher()->decide('gone.html', '', 1, self::NOT_FOUND);

        $this->assertSame(302, $decision['result']?->getStatusCode());
        $this->assertSame(Matcher::OUTCOME_ROOT_CATEGORY, $decision['considered'][0]['outcome']);
        $this->assertStringContainsString(
            'applies only in stores whose root category is 0',
            $decision['considered'][0]['detail']
        );
    }

    public function testAnAutomaticCategoryZeroRuleInAStoreWhoseRootIsZeroAnswersTheFallbackWithoutAWarning(): void
    {
        $this->rootCategoryId = 0;
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 0,
        ])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $decision = $this->matcher(null, $throttle)->decide('gone.html', '', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/', $decision['result']?->getLocation());
        $this->assertSame(Matcher::OUTCOME_ENTITY_UNAVAILABLE, $decision['considered'][0]['outcome']);
    }

    public function testAnAutomaticCategoryZeroRuleInAStoreWithARealRootWarnsAndAnswersTheFallback(): void
    {
        $this->rootCategoryId = 2;
        $this->exact[self::NOT_FOUND] = [self::rule(9, 'gone.html', [
            'source' => 'auto', 'target_type' => 'category', 'target_path' => null, 'target_entity_id' => 0,
        ])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning');

        $result = $this->matcher(null, $throttle)->match('gone.html', '', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/', $result?->getLocation());
    }

    public function testAnUnreachableExactRuleLetsAPatternAnswer(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'blog/x', ['target_type' => 'cms_page', 'target_entity_id' => 3]),
        ];
        $this->patterns[self::ALWAYS] = [self::rule(2, 'blog/*', ['target_path' => 'news/$1'])];

        $decision = $this->matcher()->decide('blog/x', '', 1, self::ALWAYS);

        $this->assertSame(2, $decision['result']?->getRedirectId());
        $this->assertSame(
            [[1, Matcher::OUTCOME_ENTITY_UNAVAILABLE], [2, Matcher::OUTCOME_MATCHED]],
            array_map(
                static fn (array $entry): array => [$entry['redirect_id'], $entry['outcome']],
                $decision['considered']
            )
        );
        $this->assertSame(['x'], $decision['considered'][1]['captures']);
        $this->assertSame(Matcher::KIND_EXACT, $decision['considered'][0]['kind']);
        $this->assertSame(Matcher::KIND_WILDCARD, $decision['considered'][1]['kind']);
    }

    /**
     * @dataProvider entityTargets
     * @param string $type
     */
    #[DataProvider('entityTargets')]
    public function testAnEntityResolvesInTheRequestsStoreView(string $type): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['target_type' => $type, 'target_entity_id' => 8])];
        $this->entityPaths[$type . '/8/1'] = 'the-' . $type . '.html';

        $this->assertSame(
            'https://shop.test/the-' . $type . '.html',
            $this->matcher()->match('old', '', 1, self::ALWAYS)?->getLocation()
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function entityTargets(): array
    {
        return ['product' => ['product'], 'category' => ['category'], 'CMS page' => ['cms_page']];
    }

    public function testARefusedLocationLetsTheNextRuleAnswerAndIsLogged(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_path' => 'javascript:alert(1)']),
            self::rule(2, 'old', ['store_id' => 0, 'target_path' => 'safe']),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            $this->stringContains('open-redirect guard'),
            $this->callback(
                static fn (array $context): bool => $context['location'] === 'javascript:alert(1)'
                    && $context['outcome'] === Matcher::OUTCOME_UNSAFE_TARGET
            )
        );

        $this->assertSame(2, $this->matcher(null, $throttle)->match('old', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testAnUnknownStatusCodeLetsTheNextRuleAnswer(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['redirect_type' => 999]),
            self::rule(2, 'old', ['store_id' => 0]),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(1, $this->stringContains('status code 999'));

        $this->assertSame(2, $this->matcher(null, $throttle)->match('old', '', 1, self::ALWAYS)?->getRedirectId());
    }

    /**
     * AC-11 through the matcher: whatever a capture holds, the location stays on the store's host.
     *
     * @dataProvider openRedirectRequests
     * @param string $path
     * @param string $location
     */
    #[DataProvider('openRedirectRequests')]
    public function testACaptureNeverLeavesTheStoresHost(string $path, string $location): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(1, 'go/*', ['target_path' => '$1'])];

        $this->assertSame($location, $this->matcher()->match($path, '', 1, self::ALWAYS)?->getLocation());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function openRedirectRequests(): array
    {
        return [
            '//host'        => ['go///evil.example', 'https://shop.test/evil.example'],
            '%2F%2Fhost'    => ['go/%2F%2Fevil.example', 'https://shop.test/evil.example'],
            '/\\host'       => ['go//%5Cevil.example', 'https://shop.test/%5Cevil.example'],
            '%5Chost'       => ['go/%5Cevil.example', 'https://shop.test/%5Cevil.example'],
            'a whole URL'   => ['go/https://evil.example', 'https://shop.test/https%3A//evil.example'],
            'javascript:'   => ['go/javascript:alert(1)', 'https://shop.test/javascript%3Aalert%281%29'],
            'CR LF'         => ['go/a%0D%0ASet-Cookie:x', 'https://shop.test/a%0D%0ASet-Cookie%3Ax'],
            'user info'     => ['go/user@evil.example', 'https://shop.test/user%40evil.example'],
        ];
    }

    public function testACaptureNeverChangesAnAbsoluteTargetsHost(): void
    {
        $this->patterns[self::ALWAYS] = [
            self::rule(1, 'out/*', ['target_path' => 'https://partner.example/$1']),
            self::rule(2, 'glued/*', ['target_path' => 'https://partner.example$1']),
        ];

        $this->assertSame(
            'https://partner.example/%40evil.example',
            $this->matcher()->match('out/@evil.example', '', 1, self::ALWAYS)?->getLocation()
        );
        $this->assertNull($this->matcher()->match('glued/.evil.example', '', 1, self::ALWAYS));
    }

    /**
     * @dataProvider queries
     * @param string $keepQuery
     * @param string $query
     * @param string $location
     */
    #[DataProvider('queries')]
    public function testTheQueryStringFollowsTheSetting(string $keepQuery, string $query, string $location): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = $keepQuery;
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['target_path' => 'new?ref=rule'])];

        $this->assertSame($location, $this->matcher()->match('old', $query, 1, self::ALWAYS)?->getLocation());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function queries(): array
    {
        return [
            'kept'                     => ['1', 'utm_source=mail', 'https://shop.test/new?ref=rule&utm_source=mail'],
            'the target wins'          => ['1', 'ref=mail&x=1', 'https://shop.test/new?ref=rule&x=1'],
            'a leading ? is ignored'   => ['1', '?utm_source=mail', 'https://shop.test/new?ref=rule&utm_source=mail'],
            'dropped when switched off' => ['0', 'utm_source=mail', 'https://shop.test/new?ref=rule'],
            'no query'                 => ['1', '', 'https://shop.test/new?ref=rule'],
        ];
    }

    /**
     * AC-19: off, nothing matches and nothing is read — not even the automatic product redirect.
     *
     * @dataProvider stages
     * @param string $stage
     */
    #[DataProvider('stages')]
    public function testTheOffSwitchMatchesNothingAndReadsNothing(string $stage): void
    {
        $this->settings[Config::XML_PATH_ENABLED] = '0';
        $this->exact[$stage] = [self::rule(1, 'old')];
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->never())->method('findExact');
        $lookup->expects($this->never())->method('findPatterns');
        $lookup->expects($this->never())->method('hasExactRules');
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->never())->method('resolve');

        $matcher  = $this->matcher($lookup, null, $productRedirect);
        $decision = $matcher->decide('old', '', 1, $stage);

        $this->assertNull($matcher->match('old', '', 1, $stage));
        $this->assertSame(Matcher::STATUS_DISABLED, $decision['status']);
        $this->assertNull($decision['result']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stages(): array
    {
        return ['always' => [self::ALWAYS], 'not found' => [self::NOT_FOUND]];
    }

    public function testEachStageSeesOnlyItsOwnRules(): void
    {
        $this->exact[self::ALWAYS]    = [self::rule(1, 'old')];
        $this->exact[self::NOT_FOUND] = [self::rule(2, 'old')];
        $matcher = $this->matcher();

        $this->assertSame(1, $matcher->match('old', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(2, $matcher->match('old', '', 1, self::NOT_FOUND)?->getRedirectId());
    }

    public function testWithoutRulesTheExactLookupIsSkipped(): void
    {
        $lookup = $this->lookup();
        $lookup->expects($this->never())->method('findExact');

        $decision = $this->matcher($lookup)->decide('old', '', 1, self::ALWAYS);

        $this->assertSame(Matcher::STATUS_NO_MATCH, $decision['status']);
        $this->assertFalse($decision['has_rules']);
        $this->assertFalse($decision['automatic_asked']);
    }

    public function testTheNotFoundStageEndsWithTheAutomaticProductRedirect(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, 'shoes.html', true);
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->once())->method('resolve')->with('café/old.html', 1)->willReturn($answer);

        $matcher  = $this->matcher(null, null, $productRedirect);
        $decision = $matcher->decide('/caf%C3%A9/old.html/', '', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/shoes.html', $decision['result']?->getLocation());
        $this->assertSame(Matcher::STATUS_MATCHED, $decision['status']);
        $this->assertTrue($decision['automatic_asked']);
    }

    public function testTheAutomaticProductRedirectKeepsTheRequestsQueryWithTheTargetsParametersWinning(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 302, 'shoes.html?ref=auto', true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);

        $matcher  = $this->matcher(null, null, $productRedirect);
        $result   = $matcher->match('old.html', 'ref=mail&utm=1', 1, self::NOT_FOUND);
        $decision = $matcher->decide('old.html', 'ref=mail&utm=1', 1, self::NOT_FOUND);

        $this->assertNotNull($result);
        $this->assertSame('https://shop.test/shoes.html?ref=auto&utm=1', $result->getLocation());
        $this->assertNull($result->getRedirectId());
        $this->assertSame(self::NOT_FOUND, $result->getStage());
        $this->assertSame(302, $result->getStatusCode());
        $this->assertTrue($result->isAutomatic());
        $this->assertEquals($result, $decision['result']);
    }

    public function testTheAutomaticProductRedirectDropsTheQueryWhenKeepQueryIsOff(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, 'shoes.html', true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);

        $result = $this->matcher(null, null, $productRedirect)->match('old.html', 'utm=1', 1, self::NOT_FOUND);

        $this->assertSame('https://shop.test/shoes.html', $result?->getLocation());
    }

    public function testAnAutomaticGoneIsPassedThroughWithoutTheQuery(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 410, null, true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);

        $result = $this->matcher(null, null, $productRedirect)->match('old.html', 'utm=1', 1, self::NOT_FOUND);

        $this->assertSame($answer, $result);
    }

    /**
     * The loop guard covers the automatic product redirect too: a location that is the requested URL
     * (a custom fallback URL set to the product's own URL) is no match, logged at most once an hour, so
     * Magento's own 404 answers. The path is passed as the storefront passes it, with its leading `/`.
     *
     * @dataProvider automaticProductLoops
     * @param array<string, string> $settings
     * @param string $location
     * @param string $query
     * @return void
     */
    #[DataProvider('automaticProductLoops')]
    public function testAnAutomaticProductRedirectToTheRequestedUrlIsNoMatch(
        array $settings,
        string $location,
        string $query
    ): void {
        $this->settings  = $settings;
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn(new MatchResult(null, self::NOT_FOUND, 301, $location, true));
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'automatic_loop',
            $this->stringContains('would redirect the URL to itself'),
            ['store_id' => 1, 'outcome' => Matcher::OUTCOME_TARGET_INVALID]
        );

        $decision = $this->matcher(null, $throttle, $productRedirect)->decide('/old.html', $query, 1, self::NOT_FOUND);

        $this->assertNull($decision['result']);
        $this->assertSame(Matcher::STATUS_NO_MATCH, $decision['status']);
        $this->assertTrue($decision['automatic_asked']);
    }

    /**
     * @return array<string, array{array<string, string>, string, string}>
     */
    public static function automaticProductLoops(): array
    {
        return [
            'the same path'                         => [[], 'old.html', ''],
            'the same path, the query carried over' => [[], 'old.html', 'utm=1'],
            'the custom fallback URL, absolute'     => [
                [
                    Config::XML_PATH_AUTOMATIC_FALLBACK     => 'url',
                    Config::XML_PATH_AUTOMATIC_FALLBACK_URL => 'https://shop.test/old.html',
                ],
                'https://shop.test/old.html',
                '',
            ],
        ];
    }

    /**
     * The automatic redirect's location is guarded like a rule's (§6.4 step 7): a protocol-relative
     * one can only land on the store's own host.
     */
    public function testTheAutomaticProductRedirectCannotLeaveTheStoresHost(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, '//evil.example/', true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);

        $result = $this->matcher(null, null, $productRedirect)->match('old.html', '', 1, self::NOT_FOUND);

        $this->assertNotNull($result);
        $this->assertSame('https://shop.test/evil.example/', $result->getLocation());
        $this->assertTrue($result->isAutomatic());
        $this->assertSame(301, $result->getStatusCode());
    }

    /**
     * @dataProvider refusedAutomaticLocations
     * @param string $location
     */
    #[DataProvider('refusedAutomaticLocations')]
    public function testAnAutomaticLocationTheGuardRefusesIsNoMatchAndIsLoggedThroughTheThrottle(string $location): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, $location, true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'automatic_unsafe_target',
            $this->stringContains('open-redirect guard'),
            $this->callback(static fn (array $context): bool => $context['outcome'] === Matcher::OUTCOME_UNSAFE_TARGET
                && $context['location'] === $location)
        );

        $this->assertNull(
            $this->matcher(null, $throttle, $productRedirect)->match('old.html', '', 1, self::NOT_FOUND)
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedAutomaticLocations(): array
    {
        return [
            'a script scheme'      => ['javascript:alert(1)'],
            'a user name'          => ['https://user@evil.example/'],
            'a backslash in a host' => ['https://shop.test\\@evil.example/'],
            'a line break'         => ["https://shop.test/a\r\nSet-Cookie: x=1"],
        ];
    }

    /**
     * A request path that isn't valid UTF-8 (`%FF` decoded) can't be cut into characters: it matches
     * no wildcard rule, and says so once an hour rather than once per probe.
     */
    public function testAPathThatIsNotValidUtf8MatchesNoPatternAndIsLoggedThroughTheThrottle(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(1, 'a/*', ['target_path' => 'b/$1'])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'invalid_utf8',
            $this->stringContains('not valid UTF-8'),
            $this->callback(static fn (array $context): bool => $context['store_id'] === 1)
        );

        $this->assertNull($this->matcher(null, $throttle)->match('a/%FF', '', 1, self::ALWAYS));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function requestLengths(): array
    {
        return [
            'path of exactly 8192'                  => [str_repeat('a', 8192), '', true],
            'path of 8193'                          => [str_repeat('a', 8193), '', false],
            'a leading / is not counted'            => ['/' . str_repeat('a', 8192), '', true],
            'nor are several leading /'             => ['//' . str_repeat('a', 8192), '', true],
            'a leading / and one byte over'         => ['/' . str_repeat('a', 8193), '', false],
            'path and query of exactly 8192'        => ['a', str_repeat('b', 8190), true],
            'path and query of 8193'                => ['a', str_repeat('b', 8191), false],
            'a leading ? is not counted'            => ['a', '?' . str_repeat('b', 8190), true],
            'an empty query adds no ?'              => [str_repeat('a', 8192), '?', true],
            'bytes, not characters'                 => [str_repeat('é', 4096), '', true],
            'one byte over, in two-byte characters' => [str_repeat('é', 4096) . 'a', '', false],
        ];
    }

    /**
     * @dataProvider requestLengths
     * @param string $path
     * @param string $query
     * @param bool $matches
     * @return void
     */
    #[DataProvider('requestLengths')]
    public function testARequestOver8192BytesMatchesNoRuleInEitherStage(
        string $path,
        string $query,
        bool $matches
    ): void {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS]    = [self::rule(1, '*', ['target_path' => 'p'])];
        $this->patterns[self::NOT_FOUND] = [self::rule(2, '*', ['target_path' => 'p'])];
        $matcher = $this->matcher();

        foreach ([self::ALWAYS, self::NOT_FOUND] as $stage) {
            $this->assertSame($matches, $matcher->match($path, $query, 1, $stage) !== null, $stage);
        }
    }

    public function testATooLongRequestSkipsTheAutomaticProductRedirectAndWarnsOnceWithTheLength(): void
    {
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->never())->method('resolve');
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'too_long',
            $this->logicalNot($this->stringContains('aaaa')),
            ['store_id' => 1, 'length' => 8193, 'stage' => self::NOT_FOUND]
        );

        $decision = $this->matcher(null, $throttle, $productRedirect)
            ->decide(str_repeat('a', 8193), '', 1, self::NOT_FOUND);

        $this->assertSame(Matcher::STATUS_TOO_LONG, $decision['status']);
        $this->assertNull($decision['result']);
        $this->assertFalse($decision['automatic_asked']);
    }

    public function testARequestAtTheCapDoesNotWarn(): void
    {
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $this->matcher(null, $throttle)->match(str_repeat('a', 8192), '', 1, self::ALWAYS);
    }

    public function testAQueryThatIsNotValidUtf8SkipsOnlyTheQueryPatterns(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS] = [
            self::rule(1, 'a?x=*', ['target_path' => 'q/$1']),
            self::rule(2, 'a*', ['target_path' => 'p']),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with('invalid_utf8');

        $result = $this->matcher(null, $throttle)->match('a', "x=\xFF", 1, self::ALWAYS);

        $this->assertSame(2, $result?->getRedirectId());
    }

    public function testARuleAnswersBeforeTheAutomaticProductRedirectIsAsked(): void
    {
        $this->exact[self::NOT_FOUND] = [self::rule(1, 'old')];
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->never())->method('resolve');

        $this->assertSame(
            1,
            $this->matcher(null, null, $productRedirect)->match('old', '', 1, self::NOT_FOUND)?->getRedirectId()
        );
    }

    public function testTheAlwaysStageNeverAsksTheAutomaticProductRedirect(): void
    {
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->never())->method('resolve');

        $this->assertNull($this->matcher(null, null, $productRedirect)->match('old', '', 1, self::ALWAYS));
    }

    public function testADecisionRecordsTheCandidatesAndTheSetting(): void
    {
        $this->settings[Config::XML_PATH_CASE_SENSITIVE] = '1';
        $this->exact[self::ALWAYS] = [self::rule(1, 'a b')];

        $decision = $this->matcher()->decide('/a%20b', '?x=1', 1, self::ALWAYS);

        $this->assertSame(self::ALWAYS, $decision['stage']);
        $this->assertSame(1, $decision['store_id']);
        $this->assertSame('/a%20b', $decision['path']);
        $this->assertSame('x=1', $decision['query']);
        $this->assertSame(['a%20b', 'a b', 'a%20b?x=1', 'a b?x=1'], $decision['candidates']);
        $this->assertTrue($decision['case_sensitive']);
        $this->assertTrue($decision['has_rules']);
        $this->assertSame(Matcher::STATUS_MATCHED, $decision['status']);
        $this->assertSame('', $decision['considered'][0]['detail']);
        $this->assertSame('a b', $decision['considered'][0]['request_path']);
    }

    public function testAnUnknownStageIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->matcher()->match('old', '', 1, 'sometimes');
    }

    public function testAnAnswerIsGivenOncePerRequestAndAgainAfterAReset(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old')];
        $lookup = $this->lookup();
        $lookup->expects($this->exactly(3))->method('findExact');
        $matcher = $this->matcher($lookup);

        $matcher->match('old', '', 1, self::ALWAYS);
        $matcher->match('old', '', 1, self::ALWAYS);
        $matcher->match('old', 'a=1', 1, self::ALWAYS);
        $matcher->_resetState();
        $matcher->match('old', '', 1, self::ALWAYS);
    }

    public function testAnswersOfDifferentStoreViewsAreKeptApart(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old'),
            self::rule(2, 'old', ['store_id' => 2]),
        ];
        $matcher = $this->matcher();

        $this->assertSame(1, $matcher->match('old', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(2, $matcher->match('old', '', 2, self::ALWAYS)?->getRedirectId());
    }

    public function testAnswersOfDifferentPathsAreKeptApart(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'a'), self::rule(2, 'b')];
        $matcher = $this->matcher();

        $this->assertSame(1, $matcher->match('a', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(2, $matcher->match('b', '', 1, self::ALWAYS)?->getRedirectId());
    }

    /**
     * The same letters split differently between the path and the query, or between the store view
     * and the path, are different requests.
     */
    public function testAnswersAreNotMixedUpWhereTheKeyPartsMeet(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'a?bc'),
            self::rule(2, 'ab?c'),
            self::rule(3, '2x'),
            self::rule(4, 'x', ['store_id' => 12]),
        ];
        $matcher = $this->matcher();

        $this->assertSame(1, $matcher->match('a', 'bc', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(2, $matcher->match('ab', 'c', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(3, $matcher->match('2x', '', 1, self::ALWAYS)?->getRedirectId());
        $this->assertSame(4, $matcher->match('x', '', 12, self::ALWAYS)?->getRedirectId());
    }

    public function testAnUnknownStageIsRefusedEvenWhenTheStoreViewIsOff(): void
    {
        $this->settings[Config::XML_PATH_ENABLED] = '0';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown redirect stage "sometimes".');

        $this->matcher()->decide('old', '', 1, 'sometimes');
    }

    public function testADisabledDecisionRecordsNothingElse(): void
    {
        $this->settings[Config::XML_PATH_ENABLED] = '0';

        $this->assertSame(
            [
                'stage'           => self::ALWAYS,
                'store_id'        => 1,
                'path'            => 'old',
                'query'           => 'a=1',
                'status'          => Matcher::STATUS_DISABLED,
                'has_rules'       => false,
                'case_sensitive'  => false,
                'candidates'      => [],
                'considered'      => [],
                'automatic_asked' => false,
                'result'          => null,
            ],
            $this->matcher()->decide('old', '?a=1', 1, self::ALWAYS)
        );
    }

    public function testARuleSeenTwiceDoesNotStopTheRulesAfterIt(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42]),
            self::rule(1, 'old', [
                'store_id'         => 0,
                'target_type'      => 'product',
                'target_path'      => null,
                'target_entity_id' => 42,
            ]),
            self::rule(2, 'old', ['store_id' => 0, 'target_path' => 'fallback']),
        ];

        $this->assertSame(2, $this->matcher()->match('old', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testACaseMismatchDoesNotStopTheRulesAfterIt(): void
    {
        $this->settings[Config::XML_PATH_CASE_SENSITIVE] = '1';
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'Old'),
            self::rule(2, 'old', ['store_id' => 0]),
        ];

        $this->assertSame(2, $this->matcher()->match('old', '', 1, self::ALWAYS)?->getRedirectId());
    }

    public function testAValidPathAndQueryAreNotLoggedAsInvalid(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS] = [self::rule(1, 'a/*', ['target_path' => 'b/$1'])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $result = $this->matcher(null, $throttle)->match('a/x', 'q=1', 1, self::ALWAYS);

        $this->assertSame(1, $result?->getRedirectId());
    }

    /**
     * What an operator reading the log gets: the store view, and the start of the path as sent.
     */
    public function testTheInvalidUtf8LogCarriesTheStoreViewAndTheFirst200CharactersOfThePath(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(1, 'a/*', ['target_path' => 'b/$1'])];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'invalid_utf8',
            'A request path or query string that is not valid UTF-8 was matched against no wildcard rule.',
            ['store_id' => 1, 'path' => 'a%2F' . str_repeat('b', 196)]
        );

        $this->matcher(null, $throttle)->match('a/' . str_repeat('b', 250) . '%FF', '', 1, self::ALWAYS);
    }

    public function testAQueryPatternDoesNotMatchARequestWithoutAQuery(): void
    {
        $this->patterns[self::ALWAYS] = [self::rule(1, 'p?*', ['target_path' => 'q'])];

        $this->assertNull($this->matcher()->match('p', '', 1, self::ALWAYS));
    }

    public function testAPatternWithoutAQueryMatchesARequestWithOne(): void
    {
        $this->settings[Config::XML_PATH_KEEP_QUERY] = '0';
        $this->patterns[self::ALWAYS] = [self::rule(1, 'blog/*', ['target_path' => 'news/$1'])];

        $this->assertSame(
            'https://shop.test/news/post',
            $this->matcher()->match('blog/post', 'a=1', 1, self::ALWAYS)?->getLocation()
        );
    }

    public function testTheRefusedLocationIsExplainedAndLoggedWithItsContext(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old', ['target_path' => 'javascript:alert(1)'])];
        $message = 'Redirect rule 1 skipped in store view 1: the open-redirect guard refused its location'
            . ' (a scheme other than http or https, another host than the target names, a user name in the'
            . ' URL, or a control character). The next matching rule answers instead.';
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            $message,
            [
                'location'     => 'javascript:alert(1)',
                'store_id'     => 1,
                'request_path' => 'old',
                'outcome'      => 'unsafe_target',
            ]
        );

        $decision = $this->matcher(null, $throttle)->decide('old', '', 1, self::ALWAYS);

        $this->assertSame($message, $decision['considered'][0]['detail']);
        $this->assertSame(Matcher::OUTCOME_UNSAFE_TARGET, $decision['considered'][0]['outcome']);
    }

    public function testAnUnreachableEntityIsLoggedWithItsExactMessageAndContext(): void
    {
        $this->exact[self::ALWAYS] = [
            self::rule(1, 'old', ['target_type' => 'product', 'target_path' => null, 'target_entity_id' => 42]),
        ];
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            1,
            'Redirect rule 1 skipped in store view 1: its target product 42 is missing, switched off,'
            . ' or has no URL in that store view. The next matching rule answers instead.',
            ['store_id' => 1, 'request_path' => 'old', 'outcome' => 'entity_unavailable']
        );

        $this->matcher(null, $throttle)->match('old', '', 1, self::ALWAYS);
    }

    public function testNothingAnsweringInTheNotFoundStageAsksTheAutomaticRedirectAndFindsNone(): void
    {
        $productRedirect = $this->createMock(ProductRedirect::class);
        $productRedirect->expects($this->once())->method('resolve')->willReturn(null);

        $decision = $this->matcher(null, null, $productRedirect)->decide('old', '', 1, self::NOT_FOUND);

        $this->assertNull($decision['result']);
        $this->assertSame(Matcher::STATUS_NO_MATCH, $decision['status']);
        $this->assertTrue($decision['automatic_asked']);
    }

    public function testTheAutomaticLocationTheGuardRefusesIsLoggedWithItsExactMessageAndContext(): void
    {
        $answer          = new MatchResult(null, self::NOT_FOUND, 301, 'javascript:alert(1)', true);
        $productRedirect = $this->createStub(ProductRedirect::class);
        $productRedirect->method('resolve')->willReturn($answer);
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'automatic_unsafe_target',
            'The automatic product redirect for store view 1 was skipped: the open-redirect guard refused'
            . ' its location (a scheme other than http or https, another host than the one it names, a'
            . ' user name in the URL, or a control character).',
            ['store_id' => 1, 'location' => 'javascript:alert(1)', 'outcome' => Matcher::OUTCOME_UNSAFE_TARGET]
        );

        $this->matcher(null, $throttle, $productRedirect)->match('old.html', '', 1, self::NOT_FOUND);
    }

    public function testAfterAResetItHoldsNothing(): void
    {
        $this->exact[self::ALWAYS] = [self::rule(1, 'old')];
        $matcher = $this->matcher();
        $matcher->match('old', '', 1, self::ALWAYS);
        $matcher->match('missing', '', 1, self::ALWAYS);

        $matcher->_resetState();

        $this->assertSame([], (new \ReflectionProperty(Matcher::class, 'answers'))->getValue($matcher));
    }

    /**
     * A rule row as Lookup returns it, in store view 1, manual, 301 to `target-<id>`.
     *
     * @param int $id
     * @param string $path
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function rule(int $id, string $path, array $overrides = []): array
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
     * The matcher with its real collaborators, over the database double.
     *
     * @param Lookup|null $lookup
     * @param Throttle|null $throttle
     * @param ProductRedirect|null $productRedirect
     * @param Fallback|null $fallback
     * @return Matcher
     */
    private function matcher(
        ?Lookup $lookup = null,
        ?Throttle $throttle = null,
        ?ProductRedirect $productRedirect = null,
        ?Fallback $fallback = null
    ): Matcher {
        $lookup ??= $this->lookupStub();
        $cache    = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturn(false);
        $patternIndex = new PatternIndex($cache, $lookup, new Pattern(), new PathNormaliser(), new Json());

        return new Matcher(
            $this->config(),
            new PathNormaliser(),
            $lookup,
            $patternIndex,
            new Pattern(),
            new Resolver($lookup, new StoreRootCategory($this->storeManager())),
            new SafeLocation($this->storeManager(), new UrlParts()),
            new QueryMerger(),
            $productRedirect ?? $this->createStub(ProductRedirect::class),
            $throttle ?? $this->createStub(Throttle::class),
            $fallback ?? new Fallback($this->config(), new StoreRootCategory($this->storeManager()))
        );
    }

    /**
     * A Lookup mock answering like the database double, for tests that set expectations.
     *
     * @return Lookup&\PHPUnit\Framework\MockObject\MockObject
     */
    private function lookup(): Lookup
    {
        $lookup = $this->createMock(Lookup::class);
        $this->answerLikeTheDatabase($lookup);

        return $lookup;
    }

    /**
     * A Lookup stub answering like the database double.
     *
     * @return Lookup
     */
    private function lookupStub(): Lookup
    {
        $lookup = $this->createStub(Lookup::class);
        $this->answerLikeTheDatabase($lookup);

        return $lookup;
    }

    /**
     * Make a Lookup double answer from this test's rows.
     *
     * @param Lookup&\PHPUnit\Framework\MockObject\Stub $lookup
     * @return void
     */
    private function answerLikeTheDatabase(Lookup $lookup): void
    {
        $inStore = static fn (array $row, int $storeId): bool => \in_array($row['store_id'], [0, $storeId], true);
        $rows    = fn (array $byStage, bool $notFoundOnly): array
            => $byStage[$notFoundOnly ? self::NOT_FOUND : self::ALWAYS] ?? [];

        $lookup->method('findExact')->willReturnCallback(
            function (array $candidates, int $storeId, bool $notFoundOnly) use ($inStore, $rows): array {
                $folded = array_map(static fn (string $c): string => mb_strtolower($c), $candidates);

                return array_values(array_filter(
                    $rows($this->exact, $notFoundOnly),
                    static fn (array $row): bool => $inStore($row, $storeId)
                        && \in_array(mb_strtolower($row['request_path']), $folded, true)
                ));
            }
        );
        $lookup->method('findPatterns')->willReturnCallback(
            fn (int $storeId, bool $notFoundOnly): array => array_values(array_filter(
                $rows($this->patterns, $notFoundOnly),
                static fn (array $row): bool => $inStore($row, $storeId)
            ))
        );
        $lookup->method('hasExactRules')->willReturnCallback(
            fn (int $storeId, bool $notFoundOnly): bool => array_filter(
                $rows($this->exact, $notFoundOnly),
                static fn (array $row): bool => $inStore($row, $storeId)
            ) !== []
        );
        $lookup->method('findEntityPath')->willReturnCallback(
            fn (string $type, int $id, int $storeId): ?string => $this->entityPaths[$type . '/' . $id . '/' . $storeId]
                ?? null
        );
    }

    /**
     * The module's config over this test's settings; defaults as config.xml has them.
     *
     * @return Config
     */
    private function config(): Config
    {
        $defaults = [
            Config::XML_PATH_ENABLED        => '1',
            Config::XML_PATH_CASE_SENSITIVE => '0',
            Config::XML_PATH_KEEP_QUERY     => '1',
        ];
        $settings    = $this->settings + $defaults;
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => (bool) ($settings[$path] ?? false)
        );
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $settings[$path] ?? null
        );

        return new Config($scopeConfig, $this->createStub(Throttle::class));
    }

    /**
     * A store manager whose store view's base link URL is https://shop.test/.
     *
     * @return StoreManagerInterface
     */
    private function storeManager(): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('isUrlSecure')->willReturn(true);
        $store->method('getBaseUrl')->willReturn('https://shop.test/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $group = $this->createStub(\Magento\Store\Api\Data\GroupInterface::class);
        $group->method('getRootCategoryId')->willReturn((string) $this->rootCategoryId);
        $storeManager->method('getGroup')->willReturn($group);

        return $storeManager;
    }
}

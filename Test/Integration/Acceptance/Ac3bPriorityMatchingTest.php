<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §9 Phase 3b, item 1: priority (`sort_order`, lower wins) decides between equally specific
 * rules, after specificity, before the lowest ID, in both stages.
 *
 * Two exact rules on one request are made with the stored forms `x y` and `x%20y` (the same trick as
 * Ac05's lowest-ID test: a request for the encoded form is a candidate for both). Two same-shape
 * wildcards are `w/*x` and `w/*-x`. The rule that must win is saved first in one case and second in
 * the other, so the lowest ID can't be why it won.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bPriorityMatchingTest extends MatcherTestCase
{
    use EntityUrls;
    use PriorityRules;

    /**
     * @dataProvider cases
     * @param string $stage
     * @param bool $winnerSavedFirst
     * @return void
     */
    #[DataProvider('cases')]
    public function testExactLowerPriorityNumberWins(string $stage, bool $winnerSavedFirst): void
    {
        $notFoundOnly = $stage === RedirectMatcherInterface::STAGE_NOT_FOUND;
        [$first, $second] = $winnerSavedFirst ? [1, 5] : [5, 1];
        $a = $this->priorityRule([
            'request_path'   => $this->prefix . 'x y',
            'target_path'    => 'a',
            'not_found_only' => $notFoundOnly,
        ], $first);
        $b = $this->priorityRule([
            'request_path'   => $this->prefix . 'x%20y',
            'target_path'    => 'b',
            'not_found_only' => $notFoundOnly,
        ], $second);

        $this->assertWinner($winnerSavedFirst ? $a : $b, $this->match($this->prefix . 'x%20y', '', null, $stage));
    }

    /**
     * @dataProvider cases
     * @param string $stage
     * @param bool $winnerSavedFirst
     * @return void
     */
    #[DataProvider('cases')]
    public function testWildcardLowerPriorityNumberWins(string $stage, bool $winnerSavedFirst): void
    {
        $notFoundOnly = $stage === RedirectMatcherInterface::STAGE_NOT_FOUND;
        [$first, $second] = $winnerSavedFirst ? [1, 5] : [5, 1];
        $a = $this->priorityRule([
            'request_path'   => $this->prefix . 'w/*x',
            'target_path'    => 'a',
            'not_found_only' => $notFoundOnly,
        ], $first);
        $b = $this->priorityRule([
            'request_path'   => $this->prefix . 'w/*-x',
            'target_path'    => 'b',
            'not_found_only' => $notFoundOnly,
        ], $second);

        $this->assertWinner($winnerSavedFirst ? $a : $b, $this->match($this->prefix . 'w/a-x', '', null, $stage));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function cases(): array
    {
        $cases = [];
        foreach ([
            'always-apply' => RedirectMatcherInterface::STAGE_ALWAYS,
            'not-found'    => RedirectMatcherInterface::STAGE_NOT_FOUND,
        ] as $label => $stage) {
            $cases[$label . ', winner saved first']  = [$stage, true];
            $cases[$label . ', winner saved second'] = [$stage, false];
        }

        return $cases;
    }

    /**
     * Specificity first: an exact rule beats a wildcard rule with a lower priority number.
     *
     * @return void
     */
    public function testExactBeatsAWildcardWithALowerPriorityNumber(): void
    {
        $this->priorityRule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'wildcard'], 0);
        $winner = $this->priorityRule(['request_path' => $this->prefix . 'w/one', 'target_path' => 'exact'], 9);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/one'));
    }

    /**
     * Specificity first, wildcards: the longer literal prefix beats a lower priority number.
     *
     * @return void
     */
    public function testWildcardLongerPrefixBeatsALowerPriorityNumber(): void
    {
        $this->priorityRule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'short'], 0);
        $winner = $this->priorityRule(['request_path' => $this->prefix . 'w/shoes/*', 'target_path' => 'long'], 9);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/shoes/red'));
    }

    /**
     * Mark's answer 1: a store-view rule beats an all-store-views rule with a lower priority number.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testExactStoreViewRuleBeatsAnAllStoreViewsRuleWithALowerPriorityNumber(): void
    {
        $storeId = $this->fixtureId('store');
        $this->priorityRule([
            'request_path' => $this->prefix . 'p',
            'target_path'  => 'all',
            'store_ids'    => [0],
        ], 0);
        $winner = $this->priorityRule([
            'request_path' => $this->prefix . 'p',
            'target_path'  => 'store',
            'store_ids'    => [$storeId],
        ], 9);

        $this->assertWinner($winner, $this->match($this->prefix . 'p', '', $storeId));
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testWildcardStoreViewRuleBeatsAnAllStoreViewsRuleWithALowerPriorityNumber(): void
    {
        $storeId = $this->fixtureId('store');
        $this->priorityRule([
            'request_path' => $this->prefix . 'w/*',
            'target_path'  => 'all',
            'store_ids'    => [0],
        ], 0);
        $winner = $this->priorityRule([
            'request_path' => $this->prefix . 'w/*',
            'target_path'  => 'store',
            'store_ids'    => [$storeId],
        ], 9);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/a', '', $storeId));
    }

    /**
     * Equal priority falls through to the lowest ID.
     *
     * @return void
     */
    public function testEqualPriorityFallsBackToTheLowestId(): void
    {
        $winner = $this->priorityRule(['request_path' => $this->prefix . 'x y', 'target_path' => 'first'], 3);
        $this->priorityRule(['request_path' => $this->prefix . 'x%20y', 'target_path' => 'second'], 3);

        $this->assertWinner($winner, $this->match($this->prefix . 'x%20y'));
    }

    /**
     * Defaults: a manual rule saved without a priority gets 0, in the saved rule and as stored.
     *
     * @return void
     */
    public function testAManualRuleSavedWithoutAPriorityGetsZero(): void
    {
        $saved = $this->priorityRule(['request_path' => $this->prefix . 'old', 'target_path' => 'new'], null);

        $this->assertSame(0, $saved->getSortOrder(), 'The saved rule.');
        $this->assertSame(0, $this->rules()->getById((int) $saved->getRedirectId())->getSortOrder(), 'As stored.');
    }

    /**
     * An explicit priority is kept.
     *
     * @return void
     */
    public function testAnExplicitPriorityIsStored(): void
    {
        $saved = $this->priorityRule(['request_path' => $this->prefix . 'old', 'target_path' => 'new'], 7);

        $this->assertSame(7, $this->rules()->getById((int) $saved->getRedirectId())->getSortOrder());
    }

    /**
     * @param RedirectInterface $winner
     * @param MatchResultInterface|null $result
     * @return void
     */
    private function assertWinner(RedirectInterface $winner, ?MatchResultInterface $result): void
    {
        $this->assertNotNull($result, 'Nothing matched.');
        $this->assertSame(
            (int) $winner->getRedirectId(),
            $result->getRedirectId(),
            \sprintf('Rule %d ("%s") should have answered.', $winner->getRedirectId(), $winner->getTargetPath())
        );
    }
}

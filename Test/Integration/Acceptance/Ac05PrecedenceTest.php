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

/**
 * PLAN-I §7 AC-5: precedence, every rung of §6.4 steps 4 and 5. (U)
 *
 * Exact (step 4): query-specific > store S > store 0 > priority (`sort_order`, lower first) > lowest ID.
 * Wildcards only when no exact rule matched (step 5): longest literal_prefix > fewest `*` > store S
 * > store 0 > priority (lower first) > lowest ID. Phase 3b replaced the manual > automatic rung with the
 * priority; Ac3bPriorityMatchingTest covers the priority rungs themselves.
 *
 * Each test sets up two rules that both match and differ in the one rung under test, and saves the
 * one that must win second wherever an ID could otherwise decide it.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac05PrecedenceTest extends MatcherTestCase
{
    use EntityUrls;

    /**
     * Query-specific beats a path rule, even one for the store view itself.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testExactQuerySpecificBeatsStoreSpecific(): void
    {
        $storeId = $this->fixtureId('store');
        $this->rule([
            'request_path' => $this->prefix . 'p',
            'target_path'  => 'store',
            'store_ids'    => [$storeId],
        ]);
        $winner = $this->rule(['request_path' => $this->prefix . 'p?x=1', 'target_path' => 'query']);

        $this->assertWinner($winner, $this->match($this->prefix . 'p', 'x=1', $storeId));
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testExactStoreSpecificBeatsAllStoreViews(): void
    {
        $storeId = $this->fixtureId('store');
        $this->rule(['request_path' => $this->prefix . 'p', 'target_path' => 'all', 'store_ids' => [0]]);
        $winner = $this->rule([
            'request_path' => $this->prefix . 'p',
            'target_path'  => 'store',
            'store_ids'    => [$storeId],
        ]);

        $this->assertWinner($winner, $this->match($this->prefix . 'p', '', $storeId));
    }

    /**
     * Saved second, so the lower ID is the automatic rule's: what makes the manual rule win is the
     * priority an automatic rule is created with (10, against a manual rule's 0), not its source.
     *
     * @return void
     */
    public function testExactManualBeatsAutomatic(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'p',
            'target_path'    => 'auto',
            'source'         => RedirectInterface::SOURCE_AUTO,
            'sort_order'     => RedirectInterface::DEFAULT_AUTOMATIC_SORT_ORDER,
            'not_found_only' => true,
        ]);
        $winner = $this->rule([
            'request_path'   => $this->prefix . 'p',
            'target_path'    => 'manual',
            'not_found_only' => true,
        ]);

        $this->assertWinner(
            $winner,
            $this->match($this->prefix . 'p', '', null, RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
    }

    /**
     * Two exact rules that tie on every other rung: one stored with the path encoded, one decoded.
     * A request in encoded form is a candidate both ways (§6.4 step 3), so both match and the lower
     * ID wins. The decoded rule is saved first and the encoded form requested, so the winner is not
     * simply the candidate tried first.
     *
     * @return void
     */
    public function testExactLowestIdBreaksATie(): void
    {
        $winner = $this->rule(['request_path' => $this->prefix . 'a b', 'target_path' => 'first']);
        $this->rule(['request_path' => $this->prefix . 'a%20b', 'target_path' => 'second']);

        $this->assertWinner($winner, $this->match($this->prefix . 'a%20b'));
    }

    /**
     * Saved second, so a lower ID can't be why the exact rule wins.
     *
     * @return void
     */
    public function testExactBeatsWildcard(): void
    {
        $this->rule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'wildcard']);
        $winner = $this->rule(['request_path' => $this->prefix . 'w/one', 'target_path' => 'exact']);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/one'));
    }

    /**
     * @return void
     */
    public function testWildcardLongestLiteralPrefixWins(): void
    {
        $this->rule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'short']);
        $winner = $this->rule(['request_path' => $this->prefix . 'w/shoes/*', 'target_path' => 'long']);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/shoes/red'));
    }

    /**
     * The same literal prefix; the pattern with fewer `*` wins.
     *
     * @return void
     */
    public function testWildcardFewestStarsWins(): void
    {
        $this->rule(['request_path' => $this->prefix . 'w/*/*', 'target_path' => 'two']);
        $winner = $this->rule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'one']);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/a/b'));
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testWildcardStoreSpecificBeatsAllStoreViews(): void
    {
        $storeId = $this->fixtureId('store');
        $this->rule(['request_path' => $this->prefix . 'w/*', 'target_path' => 'all', 'store_ids' => [0]]);
        $winner = $this->rule([
            'request_path' => $this->prefix . 'w/*',
            'target_path'  => 'store',
            'store_ids'    => [$storeId],
        ]);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/a', '', $storeId));
    }

    /**
     * @return void
     */
    public function testWildcardManualBeatsAutomatic(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'w/*',
            'target_path'    => 'auto',
            'source'         => RedirectInterface::SOURCE_AUTO,
            'sort_order'     => RedirectInterface::DEFAULT_AUTOMATIC_SORT_ORDER,
            'not_found_only' => true,
        ]);
        $winner = $this->rule([
            'request_path'   => $this->prefix . 'w/*',
            'target_path'    => 'manual',
            'not_found_only' => true,
        ]);

        $this->assertWinner(
            $winner,
            $this->match($this->prefix . 'w/a', '', null, RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
    }

    /**
     * Same literal prefix, one `*` each, same store view and source: `*x` and `*-x` both match `a-x`.
     *
     * @return void
     */
    public function testWildcardLowestIdBreaksATie(): void
    {
        $winner = $this->rule(['request_path' => $this->prefix . 'w/*x', 'target_path' => 'first']);
        $this->rule(['request_path' => $this->prefix . 'w/*-x', 'target_path' => 'second']);

        $this->assertWinner($winner, $this->match($this->prefix . 'w/a-x'));
    }

    /**
     * Assert which rule answered.
     *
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

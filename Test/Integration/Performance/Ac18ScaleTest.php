<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Performance;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\QueryLog;
use MageOS\Redirect\Test\Integration\Fixture\ScaleRuleSet;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * PLAN-I §7 AC-18: with 13,700 rules (10,000 exact, of which 230 not-found-only, and 3,700
 * wildcards across 40 first segments) — an exact match costs 1 read query; a wildcard match with a
 * warm cache costs 1 read query (the exact lookup) and no more; with count_hits on, a served rule
 * adds exactly 1 write; a store with no always-apply rules costs 0 queries at the router; timings
 * recorded, not asserted.
 *
 * The same assertions run on two sizes of the same shape (Fixture\ScaleRuleSet):
 * - reduced (280 rules), in every run;
 * - full (13,700), the Phase 5 scale run, in the `mageos-redirect-scale` group. It runs only when
 *   asked for — `--group mageos-redirect-scale` on the command line, or MAGEOS_REDIRECT_SCALE=full in
 *   the environment — and is skipped otherwise, so a normal run doesn't build 13,700 rules.
 *
 * Counted through the default connection's profiler (Fixture\QueryLog). "Warm" is a long-lived
 * process between requests: the "Redirect Rules" cache was filled by an earlier request and the
 * request-scoped state was reset (Fixture\CrossesRequestBoundaries); the measured path is a different
 * one from the warming path, so no per-path memo can answer it. The matcher is asked through
 * Api\RedirectMatcherInterface; the router's cost is observed through a storefront request for a
 * live page in the quiet store view, where only the router could touch the module's tables. The
 * quiet store view has a not-found-only rule, so it has rules — just no always-apply ones.
 *
 * Timings go to var/log/mageos-redirect-scale.log in the test installation, one JSON line per run.
 *
 * The "Redirect Rules" cache type is disabled in the integration sandbox, so it is enabled here: the
 * pattern load and the per-store "any rules?" flags must come from it, or the counts are not the
 * production ones.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac18ScaleTest extends StorefrontTestCase
{
    use EntityUrls;

    private const GROUP = 'mageos-redirect-scale';

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testTheMatcherCostsHoldOnTheReducedRuleSet(): void
    {
        $this->assertMatcherCosts(ScaleRuleSet::reduced(), 'reduced');
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testAQuietStoreCostsTheRouterNothingOnTheReducedRuleSet(): void
    {
        $this->assertQuietStoreCosts(ScaleRuleSet::reduced(), 'reduced');
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testAServedRuleAddsOneWriteOnTheReducedRuleSet(): void
    {
        $this->assertServedRuleCosts(ScaleRuleSet::reduced(), 'reduced');
    }

    /**
     * @group mageos-redirect-scale
     * @return void
     */
    #[Group(self::GROUP)]
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testTheMatcherCostsHoldOnTheFullRuleSet(): void
    {
        $this->requireFullScale();
        $this->assertMatcherCosts(ScaleRuleSet::full(), 'full');
    }

    /**
     * @group mageos-redirect-scale
     * @return void
     */
    #[Group(self::GROUP)]
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testAQuietStoreCostsTheRouterNothingOnTheFullRuleSet(): void
    {
        $this->requireFullScale();
        $this->assertQuietStoreCosts(ScaleRuleSet::full(), 'full');
    }

    /**
     * @group mageos-redirect-scale
     * @return void
     */
    #[Group(self::GROUP)]
    #[DataFixture(StoreFixture::class, as: 'quiet')]
    public function testAServedRuleAddsOneWriteOnTheFullRuleSet(): void
    {
        $this->requireFullScale();
        $this->assertServedRuleCosts(ScaleRuleSet::full(), 'full');
    }

    /**
     * Skip unless the full run was asked for.
     *
     * @return void
     */
    private function requireFullScale(): void
    {
        if (!$this->fullScaleRequested()) {
            $this->markTestSkipped(
                'The 13,700-rule run is opt-in (Phase 5): run with --group ' . self::GROUP
                . ' or MAGEOS_REDIRECT_SCALE=full.'
            );
        }
    }

    /**
     * Build the rule set in the default store view, and the quiet store view's one rule.
     *
     * Each test method builds it and makes at most one request.
     *
     * @param ScaleRuleSet $set
     * @param string $label
     * @return array<string, mixed> The timings so far
     */
    private function buildRules(ScaleRuleSet $set, string $label): array
    {
        $prefix  = (string) $this->prefix;
        $timings = ['set' => $label, 'rules' => $set->count() + 1];

        $started = microtime(true);
        foreach ($set->rules($prefix, $this->currentStoreId()) as $data) {
            $this->rule($data);
        }
        $this->rule([
            'request_path'   => $prefix . 'quiet-gone',
            'target_path'    => $prefix . 'new',
            'not_found_only' => true,
            'store_ids'      => [$this->fixtureId('quiet')],
        ]);
        $timings['build_s'] = round(microtime(true) - $started, 3);

        return $timings;
    }

    /**
     * The exact and the warm wildcard match each cost one read (no request).
     *
     * @param ScaleRuleSet $set
     * @param string $label
     * @return void
     */
    private function assertMatcherCosts(ScaleRuleSet $set, string $label): void
    {
        $timings = $this->buildRules($set, $label);
        $prefix  = (string) $this->prefix;
        $storeId = $this->currentStoreId();

        $timings['exact_ms']    = $this->assertExactMatchCostsOneRead($set, $prefix, $storeId);
        $timings['wildcard_ms'] = $this->assertWarmWildcardMatchCostsOneRead($set, $prefix, $storeId);
        $this->record($timings);
    }

    /**
     * A store view with no always-apply rules costs the router nothing (one request).
     *
     * @param ScaleRuleSet $set
     * @param string $label
     * @return void
     */
    private function assertQuietStoreCosts(ScaleRuleSet $set, string $label): void
    {
        $timings = $this->buildRules($set, $label);
        $timings['quiet_ms'] = $this->assertAQuietStoreCostsTheRouterNothing(
            $set,
            (string) $this->prefix,
            $this->fixtureId('quiet')
        );
        $this->record($timings);
    }

    /**
     * A served rule adds exactly one write (one request).
     *
     * @param ScaleRuleSet $set
     * @param string $label
     * @return void
     */
    private function assertServedRuleCosts(ScaleRuleSet $set, string $label): void
    {
        $timings = $this->buildRules($set, $label);
        $timings['served_ms'] = $this->assertAServedRuleAddsOneWrite($set, (string) $this->prefix);
        $this->record($timings);
    }

    /**
     * @param ScaleRuleSet $set
     * @param string $prefix
     * @param int $storeId
     * @return float Milliseconds for the measured match
     */
    private function assertExactMatchCostsOneRead(ScaleRuleSet $set, string $prefix, int $storeId): float
    {
        $this->assertNotNull($this->ask($set->exactPath($prefix, 1), $storeId), 'Warm-up: exact rule 1 matches.');

        $result  = null;
        $started = microtime(true);
        $queries = QueryLog::of(function () use ($set, $prefix, $storeId, &$result): void {
            $result = $this->ask($set->exactPath($prefix, 2), $storeId);
        });
        $elapsed = (microtime(true) - $started) * 1000;

        $expected = $this->baseLinkUrl() . $prefix . 'new/x/2';
        $this->assertSame($expected, $result?->getLocation(), 'Exact rule 2 answered.');
        $this->assertCount(1, $queries->all(), 'An exact match costs one query:' . $queries->describe());
        $this->assertCount(1, $queries->onRedirectTables()->reads(), 'A read of the rules:' . $queries->describe());

        return round($elapsed, 3);
    }

    /**
     * @param ScaleRuleSet $set
     * @param string $prefix
     * @param int $storeId
     * @return float
     */
    private function assertWarmWildcardMatchCostsOneRead(ScaleRuleSet $set, string $prefix, int $storeId): float
    {
        // Wildcards 1 and 1 + segments share their first segment; the first warms the cache.
        $warm     = 1;
        $measured = 1 + $set->segments;
        $this->assertNotNull($this->ask($set->wildcardPath($prefix, $warm, 'warm'), $storeId), 'Warm-up matches.');

        $result  = null;
        $started = microtime(true);
        $queries = QueryLog::of(function () use ($set, $prefix, $storeId, $measured, &$result): void {
            $result = $this->ask($set->wildcardPath($prefix, $measured, 'deep/tail'), $storeId);
        });
        $elapsed = (microtime(true) - $started) * 1000;

        $this->assertSame(
            $this->baseLinkUrl() . $set->wildcardTarget($prefix, $measured, 'deep/tail'),
            $result?->getLocation(),
            'The wildcard answered.'
        );
        $this->assertCount(1, $queries->all(), 'Only the exact lookup:' . $queries->describe());
        $this->assertCount(1, $queries->onRedirectTables()->reads(), 'The exact lookup:' . $queries->describe());

        return round($elapsed, 3);
    }

    /**
     * count_hits is on by default.
     *
     * @param ScaleRuleSet $set
     * @param string $prefix
     * @return float
     */
    private function assertAServedRuleAddsOneWrite(ScaleRuleSet $set, string $prefix): float
    {
        $response = null;
        $started  = microtime(true);
        $queries  = QueryLog::of(function () use ($set, $prefix, &$response): void {
            $response = $this->send($set->exactPath($prefix, 3));
        })->onRedirectTables();
        $elapsed  = (microtime(true) - $started) * 1000;

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $prefix . 'new/x/3');
        $this->assertCount(1, $queries->writes(), 'One write for the hit:' . $queries->describe());

        return round($elapsed, 3);
    }

    /**
     * The quiet store view: its home page is requested once, with the cache warm (filled by a matcher
     * call for that store view); the router touches none of the module's tables, and the matcher asked
     * directly runs no query at all.
     *
     * @param ScaleRuleSet $set
     * @param string $prefix
     * @param int $quiet
     * @return float
     */
    private function assertAQuietStoreCostsTheRouterNothing(ScaleRuleSet $set, string $prefix, int $quiet): float
    {
        $storeManager = $this->_objectManager->get(StoreManagerInterface::class);
        $current      = (int) $storeManager->getStore()->getId();
        try {
            $storeManager->setCurrentStore($quiet);
            // Warm the quiet store view's cached flags without a request: the matcher reads the same
            // "any rules?" flag the router does.
            $this->ask($set->exactPath($prefix, 1), $quiet);
            $this->endRequest();

            $response = null;
            $started  = microtime(true);
            $page     = QueryLog::of(function () use (&$response): void {
                $response = $this->send('');
            })->onRedirectTables();
            $elapsed  = (microtime(true) - $started) * 1000;

            $this->endRequest();
            $result  = 'unset';
            $matcher = QueryLog::of(function () use ($set, $prefix, $quiet, &$result): void {
                $result = $this->_objectManager->get(RedirectMatcherInterface::class)
                    ->match($set->exactPath($prefix, 1), '', $quiet, RedirectMatcherInterface::STAGE_ALWAYS);
            });
        } finally {
            $storeManager->setCurrentStore($current);
        }

        $this->assertNotRedirected($response, 200);
        $this->assertSame([], $page->all(), 'The router touched the module\'s tables:' . $page->describe());
        $this->assertNull($result, 'No always-apply rule applies in the quiet store view.');
        $this->assertSame([], $matcher->all(), 'The matcher ran queries:' . $matcher->describe());

        return round($elapsed, 3);
    }

    /**
     * Ask the matcher in the always stage, as a new request.
     *
     * @param string $path
     * @param int $storeId
     * @return MatchResultInterface|null
     */
    private function ask(string $path, int $storeId): ?MatchResultInterface
    {
        $this->endRequest();

        return $this->_objectManager->get(RedirectMatcherInterface::class)
            ->match($path, '', $storeId, RedirectMatcherInterface::STAGE_ALWAYS);
    }

    /**
     * Whether this run asked for the full rule set.
     *
     * @return bool
     */
    private function fullScaleRequested(): bool
    {
        if (getenv('MAGEOS_REDIRECT_SCALE') === 'full') {
            return true;
        }
        $argv = array_values(array_map('strval', (array) ($_SERVER['argv'] ?? [])));
        foreach ($argv as $i => $argument) {
            $groups = str_starts_with($argument, '--group=')
                ? substr($argument, \strlen('--group='))
                : ($argument === '--group' ? ($argv[$i + 1] ?? '') : '');
            if (\in_array(self::GROUP, explode(',', $groups), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Append the run's timings to var/log/mageos-redirect-scale.log of the test installation.
     *
     * @param array<string, mixed> $timings
     * @return void
     */
    private function record(array $timings): void
    {
        $timings = ['at' => gmdate('Y-m-d H:i:s')] + $timings;
        $this->_objectManager->get(Filesystem::class)
            ->getDirectoryWrite(DirectoryList::LOG)
            ->writeFile('mageos-redirect-scale.log', json_encode($timings) . "\n", 'a');
        $this->addToAssertionCount(1);
    }
}

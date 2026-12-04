<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\PathChecker;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use PHPUnit\Framework\TestCase;

/**
 * What matching costs on the default connection, with the rule cache warm (PLAN-I AC-18, AC-19,
 * §6.10, §6.13): 1 read for an exact match, 1 for a pattern match, 0 for a store view with no
 * active rule for the stage, 0 with the switch off; one read per PathChecker call, and nothing kept
 * between its calls.
 *
 * "Warm" is measured as a new request sees it: the rule cache holds the index, and the matcher's
 * and the index's request memos are reset first — so the count is the cache's, not the memo's.
 *
 * The Redirect Rules cache type is off in the integration sandbox by default and is switched on
 * here; it is cleaned before each test, because database isolation keeps the commit events (and so
 * the change event that cleans it) from running. The tests that assert "no rule" rely on a clean
 * sandbox.
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 * @magentoCache mageos_redirect enabled
 */
class MatcherQueryCountTest extends TestCase
{
    /**
     * @var int|null
     */
    private ?int $storeId = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->storeId = (int) $objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();
        $objectManager->get(RedirectRules::class)->clean();
        $this->newRequest();
    }

    /**
     * @return void
     */
    public function testAnExactMatchCostsOneQuery(): void
    {
        $this->saveRule('count-old', 'count-new');
        $this->warm('count-old');

        [$result, $queries] = $this->measure(fn (): ?MatchResultInterface => $this->matcher()->match(
            'count-old',
            '',
            $this->storeId,
            RedirectMatcherInterface::STAGE_ALWAYS
        ));

        $this->assertNotNull($result);
        $this->assertStringEndsWith('/count-new', (string) $result->getLocation());
        $this->assertSame(1, $queries);
    }

    /**
     * @return void
     */
    public function testAPatternMatchCostsOnlyTheExactLookup(): void
    {
        $this->saveRule('count-exact', 'count-new');
        $this->saveRule('count-cat/*', 'count-new-cat/$1');
        $this->warm('count-cat/shoes');

        [$result, $queries] = $this->measure(fn (): ?MatchResultInterface => $this->matcher()->match(
            'count-cat/shoes',
            '',
            $this->storeId,
            RedirectMatcherInterface::STAGE_ALWAYS
        ));

        $this->assertNotNull($result);
        $this->assertStringEndsWith('/count-new-cat/shoes', (string) $result->getLocation());
        $this->assertSame(1, $queries);
    }

    /**
     * Rules exist, but none is active for the always-apply stage.
     *
     * @return void
     */
    public function testAStoreViewWithoutActiveRulesForTheStageCostsNoQuery(): void
    {
        $this->saveRule('count-inactive', 'count-new', active: false);
        $this->saveRule('count-missing', 'count-new', notFoundOnly: true);
        $this->warm('count-inactive');

        [$result, $queries] = $this->measure(fn (): ?MatchResultInterface => $this->matcher()->match(
            'count-inactive',
            '',
            $this->storeId,
            RedirectMatcherInterface::STAGE_ALWAYS
        ));

        $this->assertNull($result);
        $this->assertSame(0, $queries);
    }

    /**
     * AC-19, cold: not even the rule cache is consulted.
     *
     * @magentoConfigFixture current_store mageos_redirect/general/enabled 0
     * @return void
     */
    public function testTheOffSwitchCostsNoQuery(): void
    {
        $this->saveRule('count-off', 'count-new');
        Bootstrap::getObjectManager()->get(RedirectRules::class)->clean();

        [$result, $queries] = $this->measure(fn (): ?MatchResultInterface => $this->matcher()->match(
            'count-off',
            '',
            $this->storeId,
            RedirectMatcherInterface::STAGE_ALWAYS
        ));

        $this->assertNull($result);
        $this->assertSame(0, $queries);
    }

    /**
     * @return void
     */
    public function testPathCheckerCostsOneQueryForManyPaths(): void
    {
        $this->saveRule('count-sitemap-a', 'count-new');
        $this->saveRule('count-sitemap-b', 'count-new');
        $this->saveRule('count-sitemap-cat/*', 'count-new');
        $checker = Bootstrap::getObjectManager()->get(PathChecker::class);
        $paths   = ['count-sitemap-a', 'count-live.html', 'COUNT-SITEMAP-B', 'count-sitemap-cat/x', ''];
        $checker->redirected($paths, $this->storeId);

        [$redirected, $queries] = $this->measure(
            fn (): array => $checker->redirected($paths, $this->storeId)
        );

        $this->assertSame(['count-sitemap-a', 'COUNT-SITEMAP-B', 'count-sitemap-cat/x'], $redirected);
        $this->assertSame(1, $queries);
    }

    /**
     * @return void
     */
    public function testPathCheckerCostsNoQueryWithoutAlwaysApplyRules(): void
    {
        $this->saveRule('count-sitemap-404', 'count-new', notFoundOnly: true);
        $checker = Bootstrap::getObjectManager()->get(PathChecker::class);
        $checker->redirected(['count-sitemap-404'], $this->storeId);

        [$redirected, $queries] = $this->measure(
            fn (): array => $checker->redirected(['count-sitemap-404', 'count-live.html'], $this->storeId)
        );

        $this->assertSame([], $redirected);
        $this->assertSame(0, $queries);
    }

    /**
     * The sitemap consumer is one long process: a rule saved by another process must show on the
     * next call, once the change event has cleaned the rule cache — with no reset in between.
     *
     * @return void
     */
    public function testPathCheckerKeepsNothingBetweenCalls(): void
    {
        $checker = Bootstrap::getObjectManager()->get(PathChecker::class);
        $this->assertSame([], $checker->redirected(['count-later'], $this->storeId));

        $this->saveRule('count-later', 'count-new');
        Bootstrap::getObjectManager()->get(RedirectRules::class)->clean();

        $this->assertSame(['count-later'], $checker->redirected(['count-later'], $this->storeId));
    }

    /**
     * Ask once so the rule cache holds the store view's index, then start a new request.
     *
     * @param string $path
     * @return void
     */
    private function warm(string $path): void
    {
        $this->matcher()->match($path, '', (int) $this->storeId, RedirectMatcherInterface::STAGE_ALWAYS);
        $this->newRequest();
    }

    /**
     * Forget what this request read, as the application server does between requests.
     *
     * @return void
     */
    private function newRequest(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(Matcher::class)->_resetState();
        $objectManager->get(PatternIndex::class)->_resetState();
    }

    /**
     * The shared matcher, as the storefront gets it.
     *
     * @return RedirectMatcherInterface
     */
    private function matcher(): RedirectMatcherInterface
    {
        return Bootstrap::getObjectManager()->get(RedirectMatcherInterface::class);
    }

    /**
     * Run some work and count the queries it sends on the default connection.
     *
     * @template T
     * @param callable $work
     * @phpstan-param callable(): T $work
     * @return array{0: mixed, 1: int}
     * @phpstan-return array{0: T, 1: int}
     */
    private function measure(callable $work): array
    {
        $profiler = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection()->getProfiler();
        $profiler->clear();
        $profiler->setEnabled(true);
        try {
            $result  = $work();
            $queries = (int) $profiler->getTotalNumQueries();
        } finally {
            $profiler->setEnabled(false);
        }

        return [$result, $queries];
    }

    /**
     * Save a URL rule for the default store view through the repository.
     *
     * @param string $path
     * @param string $target
     * @param bool $notFoundOnly
     * @param bool $active
     * @return void
     */
    private function saveRule(string $path, string $target, bool $notFoundOnly = false, bool $active = true): void
    {
        $objectManager = Bootstrap::getObjectManager();
        /** @var RedirectInterface $rule */
        $rule = $objectManager->create(RedirectInterface::class);
        $rule->setRequestPath($path)
            ->setTargetType(RedirectInterface::TARGET_TYPE_URL)
            ->setTargetPath($target)
            ->setRedirectType(301)
            ->setNotFoundOnly($notFoundOnly)
            ->setIsActive($active)
            ->setSource(RedirectInterface::SOURCE_MANUAL)
            ->setStoreIds([(int) $this->storeId]);
        $objectManager->get(RedirectRepositoryInterface::class)->save($rule);
    }
}

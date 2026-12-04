<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Hit;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\Config;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Model\Config as RedirectConfig;
use MageOS\Redirect\Test\Integration\Fixture\CapturesLogs;
use MageOS\Redirect\Test\Integration\Fixture\CrossesRequestBoundaries;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * Hit\Recorder against a real database (PLAN-I §6.11): one count per response (a repeat call for the
 * same rule and store view within one request counts once, Gate 4 R-security M2), last_hit_at in UTC,
 * the off switch, and a failing write that is logged and not thrown.
 *
 * Rules are built through the repository. The recorder is called directly; the storefront path
 * through the router is Ac39HitsTest. The rule's totals are read back through the repository, which
 * sums every store view.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class RecorderTest extends TestCase
{
    use CapturesLogs;
    use CrossesRequestBoundaries;
    use ManagesRules;

    private const HIT_TABLE = 'mageos_redirect_hit';

    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'hit-recorder-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Bootstrap::getObjectManager()->get(ResourceConnection::class)->setMappedTableName(self::HIT_TABLE, null);
        $this->releaseLogs();
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testEachCallCountsOnceAndSetsTheLastHitInUtc(): void
    {
        $rule    = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $storeId = $this->storeId();
        $this->assertSame(0, $this->reload($rule)->getHits());
        $this->assertNull($this->reload($rule)->getLastHitAt());
        $from = time();

        $this->recorder()->record((int) $rule->getRedirectId(), $storeId);
        $this->assertSame(1, $this->reload($rule)->getHits(), 'One call, one count.');
        $lastHit = (int) strtotime($this->reload($rule)->getLastHitAt() . ' UTC');
        $this->assertGreaterThanOrEqual($from - 60, $lastHit);
        $this->assertLessThanOrEqual(time() + 60, $lastHit);

        $this->recorder()->record((int) $rule->getRedirectId(), $storeId);
        $this->assertSame(1, $this->reload($rule)->getHits(), 'A repeat within one response counts once.');

        $this->endRequest();
        $this->recorder()->record((int) $rule->getRedirectId(), $storeId);
        $this->assertSame(2, $this->reload($rule)->getHits(), 'The next response adds to the same row.');
    }

    /**
     * Store views count in rows of their own; the rule's total sums them.
     *
     * @return void
     */
    public function testStoreViewsAreCountedSeparatelyAndSummed(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $id   = (int) $rule->getRedirectId();

        $this->recorder()->record($id, $this->storeId());
        $this->recorder()->record($id, 0);
        // A second response for store 0: within the first it would count once.
        $this->endRequest();
        $this->recorder()->record($id, 0);

        $this->assertSame(3, $this->reload($rule)->getHits());
    }

    /**
     * @return void
     */
    #[Config(RedirectConfig::XML_PATH_COUNT_HITS, 0, ScopeInterface::SCOPE_STORE, 'default')]
    public function testNothingIsCountedWhenCountHitsIsOff(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $this->recorder()->record((int) $rule->getRedirectId(), $this->storeId());

        $this->assertSame(0, $this->reload($rule)->getHits());
        $this->assertNull($this->reload($rule)->getLastHitAt());
    }

    /**
     * The hit table name resolves to a table that doesn't exist: the call returns, and critical is
     * logged naming the rule and store view.
     *
     * Broken through core's ResourceConnection::setMappedTableName(), which every resource model
     * resolves its tables through.
     *
     * @return void
     */
    public function testAFailingWriteIsLoggedAtCriticalAndNotThrown(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $id   = (int) $rule->getRedirectId();
        $this->captureLogs();
        Bootstrap::getObjectManager()->get(ResourceConnection::class)
            ->setMappedTableName(self::HIT_TABLE, self::HIT_TABLE . '_unavailable');

        $this->recorder()->record($id, $this->storeId());

        $critical = $this->loggedMessages('CRITICAL');
        $this->assertCount(1, $critical);
        $this->assertStringContainsString('rule ' . $id, $critical[0]);
        $this->assertStringContainsString('store view ' . $this->storeId(), $critical[0]);
    }

    /**
     * @return HitRecorderInterface
     */
    private function recorder(): HitRecorderInterface
    {
        return Bootstrap::getObjectManager()->get(HitRecorderInterface::class);
    }

    /**
     * @return int
     */
    private function storeId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)
            ->getDefaultStoreView()->getId();
    }

    /**
     * The rule as stored now, hit totals included.
     *
     * @param RedirectInterface $rule
     * @return RedirectInterface
     */
    private function reload(RedirectInterface $rule): RedirectInterface
    {
        return $this->rules()->getById((int) $rule->getRedirectId());
    }
}

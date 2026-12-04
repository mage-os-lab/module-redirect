<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\Config;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Config as RedirectConfig;
use MageOS\Redirect\Model\PathChecker;
use MageOS\Redirect\Model\ResourceModel\Hit as HitResource;
use MageOS\Redirect\Test\Integration\Fixture\CapturesLogs;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-39 on the storefront: a served redirect and a served 410 each count once, with
 * last_hit_at set; count_hits = 0 counts nothing; the matcher and PathChecker count nothing; a
 * failing write still serves the redirect and logs at critical. (L)
 *
 * `redirect:test` is Ac39CommandCountsNothingTest; Test a URL and the grid's sort by hits are in the
 * admin tests (Ac15AdminTestUrlTest, Ac15AdminGridTest).
 *
 * "In the serving store": getHits() sums every store view and the contract has no per-store read, so
 * hitsByStore() reads `mageos_redirect_hit` through ResourceModel\Hit's own connection and main table.
 * That is a test-only read, the way B8's DeactivatorTest moves a date; the rule's own totals are
 * still read through the repository.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac39HitsTest extends StorefrontTestCase
{
    use CapturesLogs;

    private const HIT_TABLE = 'mageos_redirect_hit';

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->_objectManager->get(ResourceConnection::class)->setMappedTableName(self::HIT_TABLE, null);
        $this->releaseLogs();
        parent::tearDown();
    }

    /**
     * @dataProvider served
     * @param int $status
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('served')]
    public function testAServedRuleCountsOnceWithItsLastHit(int $status, bool $notFoundOnly): void
    {
        $rule = $this->servedRule($status, $notFoundOnly);
        $from = time();

        $response = $this->send($this->prefix . 'old');

        $this->assertSame($status, $response->getHttpResponseCode(), 'Served from the rule.');
        $counted = $this->reload($rule);
        $this->assertSame(1, $counted->getHits());
        $this->assertSame(
            [$this->currentStoreId() => 1],
            $this->hitsByStore($rule),
            'Counted once, in the store view that served it.'
        );
        $this->assertNotNull($counted->getLastHitAt());
        $lastHit = (int) strtotime($counted->getLastHitAt() . ' UTC');
        $this->assertGreaterThanOrEqual($from - 60, $lastHit, 'last_hit_at is now, in UTC.');
        $this->assertLessThanOrEqual(time() + 60, $lastHit, 'last_hit_at is now, in UTC.');
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function served(): array
    {
        return [
            '301, always-apply'   => [301, false],
            '301, not-found-only' => [301, true],
            '410, always-apply'   => [410, false],
            '410, not-found-only' => [410, true],
        ];
    }

    /**
     * One hit already recorded, one request served: two hits. The count is a counter, not a flag.
     *
     * @return void
     */
    public function testEachServedResponseCounts(): void
    {
        $rule = $this->servedRule(301, false);

        $this->_objectManager->get(HitRecorderInterface::class)
            ->record((int) $rule->getRedirectId(), $this->currentStoreId());
        // That hit was an earlier response: end it, as production does, before serving this one.
        $this->endRequest();

        $this->send($this->prefix . 'old');

        $this->assertSame(2, $this->reload($rule)->getHits());
    }

    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    #[Config(RedirectConfig::XML_PATH_COUNT_HITS, 0, ScopeInterface::SCOPE_STORE, 'default')]
    public function testWithCountHitsOffNothingIsCounted(bool $notFoundOnly): void
    {
        $rule = $this->servedRule(301, $notFoundOnly);

        $this->assertSame(301, $this->send($this->prefix . 'old')->getHttpResponseCode(), 'Still served.');

        $this->assertSame(0, $this->reload($rule)->getHits());
        $this->assertNull($this->reload($rule)->getLastHitAt());
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }

    /**
     * Asking is not serving: the matcher and PathChecker answer, and count nothing.
     *
     * @return void
     */
    public function testTheMatcherAndPathCheckerCountNothing(): void
    {
        $rule    = $this->servedRule(301, false);
        $path    = $this->prefix . 'old';
        $storeId = $this->currentStoreId();

        $this->endRequest();
        $result = $this->_objectManager->get(RedirectMatcherInterface::class)
            ->match($path, '', $storeId, RedirectMatcherInterface::STAGE_ALWAYS);
        $checked = $this->_objectManager->get(PathChecker::class)->redirected([$path], $storeId);

        $this->assertSame((int) $rule->getRedirectId(), $result?->getRedirectId(), 'The matcher answered.');
        $this->assertSame([$path], $checked, 'PathChecker reported the path.');
        $this->assertSame(0, $this->reload($rule)->getHits());
    }

    /**
     * The hit table can't be written (its name resolves to a table that doesn't exist): the visitor
     * still gets the redirect, and the failure is logged at critical.
     *
     * The write is broken through core's ResourceConnection::setMappedTableName(), the table-name
     * map every resource model resolves its tables through, before anything in the request has
     * resolved it. ResourceModel\Hit is a standard AbstractDb that resolves its table that way (B8
     * confirmed).
     *
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testAFailingWriteStillServesTheRedirectAndLogsAtCritical(bool $notFoundOnly): void
    {
        $rule = $this->servedRule(301, $notFoundOnly);
        $this->captureLogs();
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $resource->setMappedTableName(self::HIT_TABLE, self::HIT_TABLE . '_unavailable');

        try {
            $response = $this->send($this->prefix . 'old');
        } finally {
            $resource->setMappedTableName(self::HIT_TABLE, null);
        }

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new');
        $this->assertNotEmpty($this->loggedMessages('CRITICAL'), 'The failed write is logged at critical.');
    }

    /**
     * A rule this test's `old` path is served from.
     *
     * @param int $status
     * @param bool $notFoundOnly
     * @return RedirectInterface
     */
    private function servedRule(int $status, bool $notFoundOnly): RedirectInterface
    {
        return $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $status === 410 ? null : $this->prefix . 'new',
            'redirect_type'  => $status,
            'not_found_only' => $notFoundOnly,
        ]);
    }

    /**
     * The rule's hit counts per store view, store ID => hits (test-only read, see the class docblock).
     *
     * @param RedirectInterface $rule
     * @return array<int, int>
     */
    private function hitsByStore(RedirectInterface $rule): array
    {
        $resource   = $this->_objectManager->get(HitResource::class);
        $connection = $resource->getConnection();
        $select     = $connection->select()
            ->from($resource->getMainTable(), ['store_id', 'hits'])
            ->where('redirect_id = ?', (int) $rule->getRedirectId());

        $counts = [];
        foreach ($connection->fetchPairs($select) as $storeId => $hits) {
            $counts[(int) $storeId] = (int) $hits;
        }

        return $counts;
    }

    /**
     * The rule as the repository reads it now, hit totals included.
     *
     * @param RedirectInterface $rule
     * @return RedirectInterface
     */
    private function reload(RedirectInterface $rule): RedirectInterface
    {
        return $this->rules()->getById((int) $rule->getRedirectId());
    }
}

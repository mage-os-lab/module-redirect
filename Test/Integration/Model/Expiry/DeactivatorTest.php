<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Expiry;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Cron\ExpireRules;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Test\Integration\Fixture\RulesChangedSpy;
use PHPUnit\Framework\TestCase;

/**
 * The expiry run against a real database (PLAN-I §6.11): exactly the past-due active rules are
 * deactivated, with their store views kept and `updated_at` moved, and the run emits one event, or
 * none when nothing is due.
 *
 * Runs Cron\ExpireRules::execute() directly, never through cron. The validator refuses a past date,
 * so a rule is saved with a future one and moved into the past with the rule resource model's own
 * connection, as an hour passing would. Rules under other tests' prefixes may fall due in the same
 * run, so the event is checked for this test's rules only.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class DeactivatorTest extends TestCase
{
    use ManagesRules;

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
        $this->prefix = 'expiry-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testItDeactivatesExactlyThePastDueActiveRulesAndEmitsOneEvent(): void
    {
        $due      = $this->expiring('due', '+1 day', true, [0]);
        $dueTwo   = $this->expiring('due-two', '+1 day', true, [0]);
        $later    = $this->expiring('later', '+30 days');
        $never    = $this->rule(['request_path' => $this->prefix . 'never', 'target_path' => $this->prefix . 'new']);
        $inactive = $this->expiring('inactive', '+1 day', false);
        foreach ([$due, $dueTwo, $inactive] as $rule) {
            $this->moveExpiryToThePast($rule);
        }
        $before = $this->reload($due)->getUpdatedAt();
        sleep(1); // updated_at has one-second resolution

        $spy = RulesChangedSpy::listen();
        $this->expireRules();

        foreach ([$due, $dueTwo, $inactive] as $rule) {
            $this->assertFalse($this->reload($rule)->getIsActive());
        }
        $this->assertTrue($this->reload($later)->getIsActive(), 'A later expiry stays active.');
        $this->assertTrue($this->reload($never)->getIsActive(), 'No expiry stays active.');
        $this->assertNotSame($before, $this->reload($due)->getUpdatedAt(), 'updated_at moved.');
        $this->assertSame($this->storeKey($due), $this->storeKey($this->reload($due)), 'Store views kept.');
        $this->assertNotNull($this->reload($due)->getExpiresAt(), 'The date is kept for the Expired filter.');

        $this->assertCount(1, $spy->received(), 'One event for the run.');
        $mine = array_map('intval', [
            $due->getRedirectId(), $dueTwo->getRedirectId(), $later->getRedirectId(),
            $never->getRedirectId(), $inactive->getRedirectId(),
        ]);
        $changes = array_values(array_filter(
            $spy->received()[0]->getChanges(),
            static fn (array $change): bool => \in_array((int) $change['redirect_id'], $mine, true)
        ));
        $this->assertEqualsCanonicalizing(
            [(int) $due->getRedirectId(), (int) $dueTwo->getRedirectId()],
            array_map(static fn (array $change): int => (int) $change['redirect_id'], $changes)
        );
        foreach ($changes as $change) {
            $this->assertTrue($change['before']['is_active']);
            $this->assertFalse($change['after']['is_active']);
            $this->assertSame($this->prefix . ((int) $change['redirect_id'] === (int) $due->getRedirectId()
                ? 'due' : 'due-two'), $change['before']['request_path']);
            $this->assertSame([0], $change['before']['store_ids']);
            $this->assertSame($change['before']['store_ids'], $change['after']['store_ids']);
        }
    }

    /**
     * @return void
     */
    public function testARunWithNothingDueEmitsNothing(): void
    {
        $this->expiring('later', '+30 days');
        $this->expireRules(); // clears anything another test left past due
        $spy = RulesChangedSpy::listen();

        $this->expireRules();

        $this->assertSame([], $spy->received());
    }

    /**
     * Run the cron job's entry point.
     *
     * @return void
     */
    private function expireRules(): void
    {
        Bootstrap::getObjectManager()->create(ExpireRules::class)->execute();
    }

    /**
     * Save an always-apply rule that expires at a time relative to now.
     *
     * @param string $name
     * @param string $relative strtotime() text, in the future
     * @param bool $isActive
     * @param int[] $storeIds
     * @return RedirectInterface
     */
    private function expiring(
        string $name,
        string $relative,
        bool $isActive = true,
        array $storeIds = [0]
    ): RedirectInterface {
        return $this->rule([
            'request_path' => $this->prefix . $name,
            'target_path'  => $this->prefix . 'new',
            'is_active'    => $isActive,
            'store_ids'    => $storeIds,
            'expires_at'   => gmdate('Y-m-d H:i:s', (int) strtotime($relative)),
        ]);
    }

    /**
     * Move a saved rule's expiry an hour into the past, which the validator would refuse to save.
     *
     * Written through the rule resource model's connection, outside the repository, because that is
     * the only way to get a past date into the table; it stands in for time passing.
     *
     * @param RedirectInterface $rule
     * @return void
     */
    private function moveExpiryToThePast(RedirectInterface $rule): void
    {
        $resource = Bootstrap::getObjectManager()->get(RedirectResource::class);
        $resource->getConnection()->update(
            $resource->getMainTable(),
            ['expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)],
            ['redirect_id = ?' => (int) $rule->getRedirectId()]
        );
    }

    /**
     * The rule as stored now.
     *
     * @param RedirectInterface $rule
     * @return RedirectInterface
     */
    private function reload(RedirectInterface $rule): RedirectInterface
    {
        return $this->rules()->getById((int) $rule->getRedirectId());
    }
}

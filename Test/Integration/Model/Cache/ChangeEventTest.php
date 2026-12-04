<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Cache;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\RulesChange;
use MageOS\Redirect\Test\Integration\Model\Http\SavesRules;
use PHPUnit\Framework\TestCase;

/**
 * Every rule change ends in exactly one `mageos_redirect_rules_changed` (PLAN-I §6.13): one per
 * save or delete, one for a whole ChangeBuffer::collect() — and that event cleans the rule cache.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation disabled
 * @magentoAppIsolation enabled
 */
class ChangeEventTest extends TestCase
{
    use SavesRules;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteSavedRules();
    }

    /**
     * @return void
     */
    public function testEachSaveAndDeleteDispatchesOneEventCarryingItsChange(): void
    {
        $spy = ChangeEventSpy::listen();

        $rule       = $this->saveRule('mageos-redirect-b3-event', 301, false, 'mageos-redirect-b3-first');
        $redirectId = (int) $rule->getRedirectId();
        $this->assertCount(1, $spy->received(), 'A create dispatched ' . \count($spy->received()) . ' events.');
        $created = $spy->received()[0]->getChanges();
        $this->assertCount(1, $created);
        $this->assertSame($redirectId, $created[0]['redirect_id']);
        $this->assertNull($created[0]['before']);
        $this->assertSame('mageos-redirect-b3-event', $created[0]['after']['request_path'] ?? null);

        $rule->setTargetPath('mageos-redirect-b3-second');
        $this->rules()->save($rule);
        $this->assertCount(2, $spy->received(), 'An update did not dispatch exactly one event.');
        $updated = $spy->received()[1]->getChanges();
        $this->assertSame('mageos-redirect-b3-event', $updated[0]['before']['request_path'] ?? null);
        $this->assertSame('mageos-redirect-b3-event', $updated[0]['after']['request_path'] ?? null);

        $this->rules()->deleteById($redirectId);
        $this->assertCount(3, $spy->received(), 'A delete did not dispatch exactly one event.');
        $deleted = $spy->received()[2]->getChanges();
        $this->assertSame($redirectId, $deleted[0]['redirect_id']);
        $this->assertSame('mageos-redirect-b3-event', $deleted[0]['before']['request_path'] ?? null);
        $this->assertNull($deleted[0]['after']);
    }

    /**
     * @return void
     */
    public function testACollectOfThreeSavesDispatchesOneEventWithAllThree(): void
    {
        $spy = ChangeEventSpy::listen();

        $returned = Bootstrap::getObjectManager()->get(ChangeBuffer::class)->collect(function (): string {
            $this->saveRule('mageos-redirect-b3-bulk-1');
            $this->saveRule('mageos-redirect-b3-bulk-2');
            $this->saveRule('mageos-redirect-b3-bulk-3');

            return 'saved';
        });

        $this->assertSame('saved', $returned);
        $this->assertCount(1, $spy->received(), 'Three saves in one collect() must be one event.');
        $paths = array_map(
            static fn (array $change): ?string => $change['after']['request_path'] ?? null,
            $spy->received()[0]->getChanges()
        );
        $this->assertSame(
            ['mageos-redirect-b3-bulk-1', 'mageos-redirect-b3-bulk-2', 'mageos-redirect-b3-bulk-3'],
            $paths
        );
    }

    /**
     * @magentoCache mageos_redirect enabled
     * @return void
     */
    public function testTheEventCleansTheRuleCache(): void
    {
        $cache = Bootstrap::getObjectManager()->get(RedirectRules::class);
        $cache->save('compiled', 'mageos_redirect_b3_probe');
        $this->assertSame('compiled', $cache->load('mageos_redirect_b3_probe'), 'The probe was not cached.');

        Bootstrap::getObjectManager()->get(EventManagerInterface::class)
            ->dispatch(RulesChange::EVENT_NAME, [RulesChange::EVENT_KEY => new RulesChange([])]);

        $this->assertFalse($cache->load('mageos_redirect_b3_probe'));
    }

    /**
     * @magentoCache mageos_redirect enabled
     * @return void
     */
    public function testSavingARuleCleansTheRuleCache(): void
    {
        $cache = Bootstrap::getObjectManager()->get(RedirectRules::class);
        $cache->save('compiled', 'mageos_redirect_b3_probe');

        $this->saveRule('mageos-redirect-b3-clean', 301, true);

        $this->assertFalse($cache->load('mageos_redirect_b3_probe'));
    }
}

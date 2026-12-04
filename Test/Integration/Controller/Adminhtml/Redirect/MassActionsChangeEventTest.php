<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Controller\Adminhtml\Redirect;

use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;
use MageOS\Redirect\Test\Integration\Fixture\RulesChangedSpy;

/**
 * A mass action of any size is one `mageos_redirect_rules_changed` (it runs inside
 * ChangeBuffer::collect()), and the grid's selection reaches the rules it names.
 *
 * Commit callbacks fire at the outermost commit, so database isolation is off: the rules are really
 * committed, as for a merchant, and AdminTestCase's tearDown() removes them.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class MassActionsChangeEventTest extends AdminTestCase
{
    public function testMassDisableIsOneChangeEvent(): void
    {
        $ids = $this->three();
        $spy = RulesChangedSpy::listen();

        $this->postSelection('backend/mageos_redirect/redirect/massStatus', $ids, ['status' => '0']);

        $this->assertCount(1, $spy->received(), 'One event for three saves.');
        foreach ($ids as $id) {
            $this->assertFalse($this->rules()->getById($id)->getIsActive());
        }
    }

    public function testMassDeleteIsOneChangeEvent(): void
    {
        $ids = $this->three();
        $spy = RulesChangedSpy::listen();

        $this->postSelection('backend/mageos_redirect/redirect/massDelete', $ids);

        $this->assertCount(1, $spy->received(), 'One event for three deletes.');
        foreach ($ids as $id) {
            $this->assertFalse($this->ruleExists($id));
        }
    }

    /**
     * Three active always-apply rules under this test's prefix.
     *
     * @return int[]
     */
    private function three(): array
    {
        $ids = [];
        foreach (['a', 'b', 'c'] as $name) {
            $ids[] = (int) $this->rule([
                'request_path' => $this->prefix . $name,
                'target_path'  => $this->prefix . 'new',
            ])->getRedirectId();
        }

        return $ids;
    }
}

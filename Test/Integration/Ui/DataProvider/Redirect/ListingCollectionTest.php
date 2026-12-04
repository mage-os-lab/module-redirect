<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Ui\DataProvider\Redirect;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Ui\DataProvider\Redirect\ListingCollection;
use PHPUnit\Framework\TestCase;

/**
 * The grid's collection against a real database: the Expired filter finds rules that are off with a
 * passed expiry and no others, and rows carry their store views and hit totals.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class ListingCollectionTest extends TestCase
{
    use ManagesRules;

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
        $this->deleteRules();
        $this->cleanRuleCache();
    }

    public function testTheExpiredFilterFindsOnlyOffRulesWhoseDatePassed(): void
    {
        $prefix  = 'lc-' . uniqid() . '/';
        $expired = $this->rule([
            'request_path' => $prefix . 'expired',
            'target_path'  => 'x',
            'expires_at'   => gmdate('Y-m-d H:i:s', strtotime('+1 day')),
        ]);
        $this->moveExpiryToThePast($expired, false);
        // Still active though its date passed: the job has not run yet, so it is not "expired" yet.
        $stillOn = $this->rule([
            'request_path' => $prefix . 'still-on',
            'target_path'  => 'x',
            'expires_at'   => gmdate('Y-m-d H:i:s', strtotime('+1 day')),
        ]);
        $this->moveExpiryToThePast($stillOn, true);
        // Off for another reason, with no date.
        $this->rule(['request_path' => $prefix . 'off', 'target_path' => 'x', 'is_active' => false]);

        $found = $this->collection($prefix)->addFieldToFilter(ListingCollection::EXPIRED_FIELD, ['eq' => 1]);

        $this->assertSame([(int) $expired->getRedirectId()], array_map('intval', $found->getAllIds()));
    }

    public function testRowsCarryStoreViewsAndHitTotals(): void
    {
        $prefix = 'lc-' . uniqid() . '/';
        $rule   = $this->rule(['request_path' => $prefix . 'a', 'target_path' => 'x', 'store_ids' => [0]]);

        $items = $this->collection($prefix)->getItems();

        $this->assertCount(1, $items);
        $item = reset($items);
        $this->assertSame([0], $item->getData('store_ids'));
        $this->assertSame(0, (int) $item->getData('hits'));
        $this->assertSame((int) $rule->getRedirectId(), (int) $item->getId());
        $this->assertSame(0, (int) $item->getData('expired'));
    }

    /**
     * The grid's collection narrowed to a path prefix.
     *
     * @param string $prefix
     * @return ListingCollection
     */
    private function collection(string $prefix): ListingCollection
    {
        $collection = Bootstrap::getObjectManager()->create(ListingCollection::class);
        $collection->addFieldToFilter('request_path', ['like' => $prefix . '%']);

        return $collection;
    }

    /**
     * Put a rule's expiry in the past through the resource model, past the validator (which refuses
     * such a date, correctly, on a save from the admin).
     *
     * @param RedirectInterface $rule
     * @param bool $active
     * @return void
     */
    private function moveExpiryToThePast(RedirectInterface $rule, bool $active): void
    {
        $model = $this->rules()->getById((int) $rule->getRedirectId());
        $model->setExpiresAt(gmdate('Y-m-d H:i:s', strtotime('-1 hour')));
        $model->setIsActive($active);
        Bootstrap::getObjectManager()->get(RedirectResource::class)->save($model);
    }
}

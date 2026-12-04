<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Test\Fixture\Group as GroupFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;

/**
 * PLAN-I §9 Phase 3b, item 3 and Mark's answer 4: category 0 as a rule target.
 *
 * - an all-store-views rule can be saved, and doesn't redirect in a store view whose store has a
 *   real root;
 * - a rule limited to store views whose store has a real root is refused;
 * - in a store view whose store has root 0 the rule is accepted, and there is still no page.
 *
 * Through the matcher; Ac3bCategoryZeroRequestTest makes the storefront request.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bCategoryZeroTest extends MatcherTestCase
{
    use EntityUrls;

    /**
     * @return void
     */
    public function testAnAllStoreViewsRuleIsSavedAndDoesNotApplyWhereTheRootIsReal(): void
    {
        $rule = $this->categoryZeroRule([0]);

        $this->assertGreaterThan(0, (int) $rule->getRedirectId(), 'It was saved.');
        $this->assertSame(0, $this->rules()->getById((int) $rule->getRedirectId())->getTargetEntityId());
        $this->assertNull($this->match($this->prefix . 'old'), 'No redirect in the default store view.');
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store')]
    public function testARuleLimitedToAStoreViewWithARealRootIsRefused(): void
    {
        $storeId = $this->fixtureId('store');

        try {
            $this->categoryZeroRule([$storeId]);
            $this->fail('A category 0 rule limited to a real-root store view was saved.');
        } catch (LocalizedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame([], $this->rulesUnder($this->prefix), 'Nothing was stored.');
    }

    /**
     * @return void
     */
    public function testARuleLimitedToTheDefaultStoreViewIsRefused(): void
    {
        try {
            $this->categoryZeroRule([$this->defaultStoreId()]);
            $this->fail('A category 0 rule limited to the default store view was saved.');
        } catch (LocalizedException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame([], $this->rulesUnder($this->prefix), 'Nothing was stored.');
    }

    /**
     * A store group whose root is 0: a rule limited to its store view is accepted, and still finds no
     * page.
     *
     * @return void
     */
    #[DataFixture(GroupFixture::class, ['root_category_id' => 0], 'group0')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group0.id$'], 'store0')]
    public function testInAStoreWithRootZeroTheRuleIsAcceptedButStillFindsNoPage(): void
    {
        $storeId = $this->fixtureId('store0');
        $this->assertSame(0, $this->rootCategoryOf($storeId), 'Precondition: the fixture store has root 0.');

        $rule = $this->categoryZeroRule([$storeId]);

        $this->assertGreaterThan(0, (int) $rule->getRedirectId(), 'It was saved.');
        $this->assertNull($this->match($this->prefix . 'old', '', $storeId), 'No page: no redirect.');
    }

    /**
     * An all-store-views rule in the root-0 store view: still no page.
     *
     * @return void
     */
    #[DataFixture(GroupFixture::class, ['root_category_id' => 0], 'group0')]
    #[DataFixture(StoreFixture::class, ['store_group_id' => '$group0.id$'], 'store0')]
    public function testAnAllStoreViewsRuleFindsNoPageInTheRootZeroStoreEither(): void
    {
        $storeId = $this->fixtureId('store0');
        $this->categoryZeroRule([0]);

        $this->assertNull($this->match($this->prefix . 'old', '', $storeId));
    }

    /**
     * @param int[] $storeIds
     * @return RedirectInterface
     */
    private function categoryZeroRule(array $storeIds): RedirectInterface
    {
        return $this->rule([
            'request_path'     => $this->prefix . 'old',
            'target_type'      => RedirectInterface::TARGET_TYPE_CATEGORY,
            'target_path'      => null,
            'target_entity_id' => 0,
            'store_ids'        => $storeIds,
        ]);
    }

    /**
     * @param int $storeId
     * @return int
     */
    private function rootCategoryOf(int $storeId): int
    {
        return (int) \Magento\TestFramework\Helper\Bootstrap::getObjectManager()
            ->get(\Magento\Store\Model\StoreManagerInterface::class)
            ->getStore($storeId)
            ->getGroup()
            ->getRootCategoryId();
    }
}

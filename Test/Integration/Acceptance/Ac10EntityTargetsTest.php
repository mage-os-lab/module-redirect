<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\CapturesLogs;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;

/**
 * PLAN-I §7 AC-10: entity targets resolve per store; an inactive target skips the rule and logs once.
 *
 * §6.4 step 6: a product, category or CMS page target resolves to that entity's URL in the store
 * view asked about; an inactive or missing one means the rule doesn't match, logged at most once an
 * hour per rule (Log\Throttle). The expected URLs are read from core's URL rewrites, so nothing is
 * assumed about URL keys or suffixes. The Location's query, if any, is not compared: the contract
 * doesn't fix whether a store parameter is added.
 *
 * No application area: the store-scoped product save runs in the global area, as core's fixtures do.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac10EntityTargetsTest extends MatcherTestCase
{
    use CapturesLogs;
    use EntityUrls;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->releaseLogs();
        parent::tearDown();
    }

    /**
     * The product has its own URL key in store view B, so its URLs differ: each store view's rule
     * answer is that store view's URL.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testAProductTargetResolvesToItsUrlInEachStoreView(): void
    {
        $storeA = $this->defaultStoreId();
        $storeB = $this->fixtureId('store_b');
        $this->giveProductAUrlKeyIn($storeB, 'ac10-' . uniqid() . '-b');
        $rule = $this->entityRule(RedirectInterface::TARGET_TYPE_PRODUCT, $this->fixtureId('product'));

        foreach ([$storeA, $storeB] as $storeId) {
            $this->assertResolvesTo(
                $this->match($this->prefix . 'old', '', $storeId),
                $rule,
                $this->baseLinkUrl($storeId) . $this->productPath('product', $storeId)
            );
        }
        $this->assertNotSame($this->productPath('product', $storeA), $this->productPath('product', $storeB));
    }

    /**
     * @return void
     */
    #[DataFixture(CategoryFixture::class, as: 'category')]
    public function testACategoryTargetResolvesToItsUrl(): void
    {
        $categoryId = $this->fixtureId('category');
        $rule       = $this->entityRule(RedirectInterface::TARGET_TYPE_CATEGORY, $categoryId);

        $this->assertResolvesTo(
            $this->match($this->prefix . 'old'),
            $rule,
            $this->baseLinkUrl() . $this->entityPath('category', $categoryId)
        );
    }

    /**
     * @return void
     */
    public function testACmsPageTargetResolvesToItsUrl(): void
    {
        $page = $this->cmsPage($this->prefix . 'page');
        $rule = $this->entityRule(RedirectInterface::TARGET_TYPE_CMS_PAGE, (int) $page->getId());

        $this->assertResolvesTo(
            $this->match($this->prefix . 'old'),
            $rule,
            $this->baseLinkUrl() . $this->entityPath('cms-page', (int) $page->getId())
        );
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, ['status' => Status::STATUS_DISABLED], 'product')]
    public function testADisabledProductTargetSkipsTheRuleAndLogsOnce(): void
    {
        $this->assertSkippedAndLoggedOnce(RedirectInterface::TARGET_TYPE_PRODUCT, $this->fixtureId('product'));
    }

    /**
     * @return void
     */
    #[DataFixture(CategoryFixture::class, ['is_active' => false], 'category')]
    public function testAnInactiveCategoryTargetSkipsTheRuleAndLogsOnce(): void
    {
        $this->assertSkippedAndLoggedOnce(RedirectInterface::TARGET_TYPE_CATEGORY, $this->fixtureId('category'));
    }

    /**
     * @return void
     */
    public function testAnInactiveCmsPageTargetSkipsTheRuleAndLogsOnce(): void
    {
        $page = $this->cmsPage($this->prefix . 'inactive', false);

        $this->assertSkippedAndLoggedOnce(RedirectInterface::TARGET_TYPE_CMS_PAGE, (int) $page->getId());
    }

    /**
     * A target ID no product has (the largest an unsigned int column holds).
     *
     * @return void
     */
    public function testAMissingProductTargetSkipsTheRuleAndLogsOnce(): void
    {
        $this->assertSkippedAndLoggedOnce(RedirectInterface::TARGET_TYPE_PRODUCT, 4294967295);
    }

    /**
     * Two requests for the rule's path: neither is answered, and only the first logs. Between them
     * the request ends (match() does that), so the throttle is not an in-memory flag of one request.
     *
     * @param string $targetType
     * @param int $entityId
     * @return void
     */
    private function assertSkippedAndLoggedOnce(string $targetType, int $entityId): void
    {
        $this->entityRule($targetType, $entityId);
        $this->captureLogs();

        $this->assertNull($this->match($this->prefix . 'old'), 'First request: the rule is skipped.');
        $afterFirst = $this->loggedMessages();
        $this->assertNull($this->match($this->prefix . 'old'), 'Second request: still skipped.');
        $afterSecond = $this->loggedMessages();

        $this->assertCount(1, $afterFirst, 'One log record for the unavailable target: ' . implode(' | ', $afterFirst));
        $this->assertSame($afterFirst, $afterSecond, 'No second record within the hour.');
    }

    /**
     * Save an always-apply rule from this test's `old` path to an entity.
     *
     * @param string $targetType
     * @param int $entityId
     * @return RedirectInterface
     */
    private function entityRule(string $targetType, int $entityId): RedirectInterface
    {
        return $this->rule([
            'request_path'     => $this->prefix . 'old',
            'target_type'      => $targetType,
            'target_path'      => null,
            'target_entity_id' => $entityId,
        ]);
    }

    /**
     * Assert the rule answered with a 301 to the URL, its query aside.
     *
     * @param MatchResultInterface|null $result
     * @param RedirectInterface $rule
     * @param string $url
     * @return void
     */
    private function assertResolvesTo(?MatchResultInterface $result, RedirectInterface $rule, string $url): void
    {
        $this->assertNotNull($result, 'The rule did not answer.');
        $this->assertSame((int) $rule->getRedirectId(), $result->getRedirectId());
        $this->assertSame(301, $result->getStatusCode());
        $this->assertSame($url, explode('?', (string) $result->getLocation(), 2)[0]);
    }

    /**
     * Give the fixture product a URL key of its own in a store view; core rewrites its URLs there.
     *
     * @param int $storeId
     * @param string $urlKey
     * @return void
     */
    private function giveProductAUrlKeyIn(int $storeId, string $urlKey): void
    {
        $repository = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $sku        = (string) DataFixtureStorageManager::getStorage()->get('product')->getSku();
        $product    = $repository->get($sku, true, $storeId, true);
        $product->setStoreId($storeId);
        $product->setUrlKey($urlKey);
        $repository->save($product);
    }
}

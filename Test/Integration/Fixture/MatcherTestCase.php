<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use PHPUnit\Framework\TestCase;

/**
 * Base for the acceptance tests whose subject is matching, not the router: they ask
 * Api\RedirectMatcherInterface, the one service every caller asks (PLAN-I §6.3).
 *
 * Each match() is its own request: the request-scoped state is reset before it, the caches are kept
 * (CrossesRequestBoundaries). So a rule changed between two matches must reach the second through
 * the change event's cache clean, as it must between two storefront requests.
 *
 * Every concrete test class declares, in its own docblock: `@magentoAppArea frontend`,
 * `@magentoAppIsolation enabled` and `@magentoDbIsolation disabled` (rules are committed so their
 * change events run; tearDown() deletes them).
 */
abstract class MatcherTestCase extends TestCase
{
    use CreatesCmsPages;
    use CrossesRequestBoundaries;
    use ManagesRules;

    /**
     * This test's path prefix, e.g. `ac04-6578c0a1b2c3d/`.
     *
     * @var string|null
     */
    protected ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $short        = substr(static::class, (int) strrpos(static::class, '\\') + 1);
        $this->prefix = strtolower(substr($short, 0, 4)) . '-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->deleteCmsPages();
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * Ask the matcher, as a new request would.
     *
     * @param string $path
     * @param string $query
     * @param int|null $storeId Null for the default store view
     * @param string $stage
     * @return MatchResultInterface|null
     */
    protected function match(
        string $path,
        string $query = '',
        ?int $storeId = null,
        string $stage = RedirectMatcherInterface::STAGE_ALWAYS
    ): ?MatchResultInterface {
        $this->endRequest();

        return Bootstrap::getObjectManager()->get(RedirectMatcherInterface::class)
            ->match($path, $query, $storeId ?? $this->defaultStoreId(), $stage);
    }

    /**
     * Assert that a path is answered by the rule, with the status code and Location given.
     *
     * @param MatchResultInterface|null $result
     * @param int $redirectId
     * @param string|null $location
     * @param int $status
     * @return void
     */
    protected function assertAnsweredBy(
        ?MatchResultInterface $result,
        int $redirectId,
        ?string $location,
        int $status = 301
    ): void {
        $this->assertNotNull($result, 'The path matched no rule.');
        $this->assertSame($redirectId, $result->getRedirectId(), 'The rule that answered.');
        $this->assertSame($status, $result->getStatusCode(), 'Status code.');
        $this->assertSame($location, $result->getLocation(), 'Location.');
    }

    /**
     * The default store view's ID.
     *
     * @return int
     */
    protected function defaultStoreId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }

    /**
     * The store view's base link URL, which relative targets are placed under (PLAN-I §6.4 step 7).
     *
     * @param int|null $storeId Null for the default store view
     * @return string
     */
    protected function baseLinkUrl(?int $storeId = null): string
    {
        return (string) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)
            ->getStore($storeId ?? $this->defaultStoreId())
            ->getBaseUrl(UrlInterface::URL_TYPE_LINK);
    }
}

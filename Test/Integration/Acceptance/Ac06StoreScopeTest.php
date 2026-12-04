<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-6: store scope — a store-B rule never fires on store A; store 0 fires everywhere.
 *
 * Store A is the default store view, store B a second one in the same website. Exact and wildcard
 * rules, in both stages.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac06StoreScopeTest extends MatcherTestCase
{
    use EntityUrls;

    /**
     * @dataProvider shapes
     * @param string $pattern Request path under the prefix
     * @param string $request Requested path under the prefix
     * @param string $stage
     * @return void
     */
    #[DataProvider('shapes')]
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testAStoreBRuleNeverFiresOnStoreA(string $pattern, string $request, string $stage): void
    {
        $storeB = $this->fixtureId('store_b');
        $rule   = $this->rule([
            'request_path'   => $this->prefix . $pattern,
            'target_path'    => $this->prefix . 'target',
            'not_found_only' => $stage === RedirectMatcherInterface::STAGE_NOT_FOUND,
            'store_ids'      => [$storeB],
        ]);

        $this->assertNull($this->match($this->prefix . $request, '', $this->defaultStoreId(), $stage), 'Store A.');
        $this->assertAnsweredBy(
            $this->match($this->prefix . $request, '', $storeB, $stage),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl($storeB) . $this->prefix . 'target'
        );
    }

    /**
     * @dataProvider shapes
     * @param string $pattern
     * @param string $request
     * @param string $stage
     * @return void
     */
    #[DataProvider('shapes')]
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testAnAllStoreViewsRuleFiresEverywhere(string $pattern, string $request, string $stage): void
    {
        $rule = $this->rule([
            'request_path'   => $this->prefix . $pattern,
            'target_path'    => $this->prefix . 'target',
            'not_found_only' => $stage === RedirectMatcherInterface::STAGE_NOT_FOUND,
            'store_ids'      => [0],
        ]);

        foreach ([$this->defaultStoreId(), $this->fixtureId('store_b')] as $storeId) {
            $this->assertAnsweredBy(
                $this->match($this->prefix . $request, '', $storeId, $stage),
                (int) $rule->getRedirectId(),
                $this->baseLinkUrl($storeId) . $this->prefix . 'target'
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function shapes(): array
    {
        $always   = RedirectMatcherInterface::STAGE_ALWAYS;
        $notFound = RedirectMatcherInterface::STAGE_NOT_FOUND;

        return [
            'exact, always-apply'      => ['old', 'old', $always],
            'exact, not-found-only'    => ['old', 'old', $notFound],
            'wildcard, always-apply'   => ['old/*', 'old/a', $always],
            'wildcard, not-found-only' => ['old/*', 'old/a', $notFound],
        ];
    }
}

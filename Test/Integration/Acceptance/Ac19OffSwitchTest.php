<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\Config;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Config as RedirectConfig;
use MageOS\Redirect\Test\Integration\Fixture\QueryLog;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-19: off switch — enabled = 0 → no redirect and no query.
 *
 * Counted through the default connection's profiler. A storefront request runs core's own queries
 * too, so there the count is of statements naming the module's tables; the matcher alone must run
 * none at all. The same request with the switch on is the control: it does query the module's
 * tables and redirect, so a zero below is not the counter seeing nothing.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac19OffSwitchTest extends StorefrontTestCase
{
    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    #[Config(RedirectConfig::XML_PATH_ENABLED, 0, ScopeInterface::SCOPE_STORE, 'default')]
    public function testSwitchedOffARequestIsNotRedirectedAndTheModulesTablesAreNotRead(bool $notFoundOnly): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => $notFoundOnly,
        ]);

        $response = null;
        $queries  = QueryLog::of(function () use (&$response): void {
            $response = $this->send($this->prefix . 'old');
        })->onRedirectTables();

        $this->assertNotRedirected($response, 404);
        $this->assertSame([], $queries->all(), 'Statements on the module\'s tables:' . $queries->describe());
    }

    /**
     * The control: switched on, the same request queries the module's tables and is redirected.
     *
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testSwitchedOnTheSameRequestIsRedirected(bool $notFoundOnly): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => $notFoundOnly,
        ]);

        $response = null;
        $queries  = QueryLog::of(function () use (&$response): void {
            $response = $this->send($this->prefix . 'old');
        })->onRedirectTables();

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new');
        $this->assertNotSame([], $queries->reads(), 'The counter sees the module\'s reads.');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }

    /**
     * The matcher itself, asked directly in both stages: no answer, and no statement of any kind.
     *
     * @return void
     */
    #[Config(RedirectConfig::XML_PATH_ENABLED, 0, ScopeInterface::SCOPE_STORE, 'default')]
    public function testSwitchedOffTheMatcherRunsNoQueryAtAll(): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $this->rule([
            'request_path'   => $this->prefix . 'gone/*',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);
        $matcher = Bootstrap::getObjectManager()->get(RedirectMatcherInterface::class);
        $storeId = $this->currentStoreId();
        $this->endRequest();

        $always   = RedirectMatcherInterface::STAGE_ALWAYS;
        $notFound = RedirectMatcherInterface::STAGE_NOT_FOUND;
        $results  = [];
        $queries  = QueryLog::of(function () use ($matcher, $storeId, $always, $notFound, &$results): void {
            $results[] = $matcher->match($this->prefix . 'old', '', $storeId, $always);
            $results[] = $matcher->match($this->prefix . 'gone/x', '', $storeId, $notFound);
        });

        $this->assertSame([null, null], $results);
        $this->assertSame([], $queries->all(), 'Statements:' . $queries->describe());
    }
}

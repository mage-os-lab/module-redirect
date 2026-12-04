<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §9 Phase 3b, item 3: an all-store-views manual rule with target category 0 doesn't redirect
 * a storefront request in a store view whose store has a real root; the request is a plain 404.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bCategoryZeroRequestTest extends StorefrontTestCase
{
    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testAnAllStoreViewsCategoryZeroRuleDoesNotRedirect(bool $notFoundOnly): void
    {
        $this->rule([
            'request_path'     => $this->prefix . 'old',
            'target_type'      => RedirectInterface::TARGET_TYPE_CATEGORY,
            'target_path'      => null,
            'target_entity_id' => 0,
            'store_ids'        => [0],
            'not_found_only'   => $notFoundOnly,
        ]);

        $response = $this->send($this->prefix . 'old');

        $this->assertNotRedirected($response, 404);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }
}

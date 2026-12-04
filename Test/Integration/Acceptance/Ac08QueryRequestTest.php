<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;

/**
 * PLAN-I §7 AC-8 through the storefront: the router and the not-found handler pass the request's
 * real query string to the matcher.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac08QueryRequestTest extends StorefrontTestCase
{
    /**
     * @return void
     */
    public function testTheRequestsQueryIsCarriedToTheTarget(): void
    {
        $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new']);

        $this->assertRedirectsTo(
            $this->send($this->prefix . 'path?utm_source=mail'),
            301,
            $this->baseLinkUrl() . $this->prefix . 'new?utm_source=mail'
        );
    }

    /**
     * @return void
     */
    public function testANotFoundOnlyQueryRuleMatchesTheRequestsQuery(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'list?id=7',
            'target_path'    => $this->prefix . 'item-7',
            'not_found_only' => true,
        ]);

        $this->assertRedirectsTo(
            $this->send($this->prefix . 'list?id=7'),
            301,
            $this->baseLinkUrl() . $this->prefix . 'item-7?id=7'
        );
    }
}

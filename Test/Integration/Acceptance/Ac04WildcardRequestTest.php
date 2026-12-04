<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;

/**
 * PLAN-I §7 AC-4 through the storefront: a wildcard rule answers a real request, in both stages.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac04WildcardRequestTest extends StorefrontTestCase
{
    /**
     * @return void
     */
    public function testAnAlwaysApplyWildcardRedirectsARequest(): void
    {
        $this->rule([
            'request_path' => $this->prefix . 'old-cat/*',
            'target_path'  => $this->prefix . 'new-cat/$1',
        ]);

        $this->assertRedirectsTo(
            $this->send($this->prefix . 'old-cat/shoes/red'),
            301,
            $this->baseLinkUrl() . $this->prefix . 'new-cat/shoes/red'
        );
    }

    /**
     * @return void
     */
    public function testANotFoundOnlyWildcardRedirectsAnUnknownPath(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old-cat/*',
            'target_path'    => $this->prefix . 'new-cat/$1',
            'not_found_only' => true,
        ]);

        $this->assertRedirectsTo(
            $this->send($this->prefix . 'old-cat/boots'),
            301,
            $this->baseLinkUrl() . $this->prefix . 'new-cat/boots'
        );
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: the grid page — Marketing › SEO › Redirects — renders the listing component
 * `mageos_redirect_listing`, behind MageOS_Redirect::redirect (core's ACL tests run on $uri).
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminIndexTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/index';

    /**
     * @return void
     */
    public function testTheGridPageRendersTheListing(): void
    {
        $this->dispatch($this->uri);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString('mageos_redirect_listing', (string) $this->getResponse()->getBody());
    }
}

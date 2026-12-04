<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: "Add New Redirect" renders the form component `mageos_redirect_form`, behind its
 * ACL resource (core's ACL tests run on $uri).
 *
 * §6.14: `new`, ADMIN_RESOURCE MageOS_Redirect::redirect_save, GET, forwards to edit.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminNewTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect_save';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/new';

    /**
     * @return void
     */
    public function testTheNewRulePageRendersTheForm(): void
    {
        $this->dispatch($this->uri);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString('mageos_redirect_form', (string) $this->getResponse()->getBody());
    }
}

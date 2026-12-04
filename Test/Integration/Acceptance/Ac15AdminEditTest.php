<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Message\MessageInterface;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: editing a rule renders the form component `mageos_redirect_form` for it; an
 * unknown ID goes back to the grid with an error; behind its ACL resource (core's ACL tests run on
 * $uri, without an ID).
 *
 * §6.14: `edit`, ADMIN_RESOURCE MageOS_Redirect::redirect, GET parameter `redirect_id`.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminEditTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/edit';

    /**
     * @return void
     */
    public function testARuleOpensInTheForm(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $this->dispatch($this->uri . '/redirect_id/' . (int) $rule->getRedirectId());

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertStringContainsString('mageos_redirect_form', (string) $this->getResponse()->getBody());
    }

    /**
     * @return void
     */
    public function testAnUnknownRuleGoesBackToTheGridWithAnError(): void
    {
        $this->dispatch($this->uri . '/redirect_id/4294967295');

        $this->assertRedirect($this->stringContains('mageos_redirect/redirect'));
        $this->assertSessionMessages(
            $this->logicalNot($this->isEmpty()),
            MessageInterface::TYPE_ERROR
        );
    }
}

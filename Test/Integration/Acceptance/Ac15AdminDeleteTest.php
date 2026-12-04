<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: the form's Delete deletes the rule, behind MageOS_Redirect::redirect_delete, POST
 * only (core's ACL tests run on $uri).
 *
 * §6.14: `delete`, POST only, parameter `redirect_id`.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminDeleteTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect_delete';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/delete';

    /**
     * @var string|null
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    /**
     * @return void
     */
    public function testTheRuleIsDeleted(): void
    {
        $deleted = $this->rule(['request_path' => $this->prefix . 'a', 'target_path' => $this->prefix . 'new']);
        $kept    = $this->rule(['request_path' => $this->prefix . 'b', 'target_path' => $this->prefix . 'new']);

        $this->post($this->uri, ['redirect_id' => (string) $deleted->getRedirectId()]);

        $this->assertRedirect($this->stringContains('mageos_redirect/redirect'));
        $this->assertFalse($this->ruleExists((int) $deleted->getRedirectId()));
        $this->assertTrue($this->ruleExists((int) $kept->getRedirectId()));
    }

    /**
     * A GET (a link, a prefetch, an image tag) deletes nothing.
     *
     * @return void
     */
    public function testAGetDeletesNothing(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'a', 'target_path' => $this->prefix . 'new']);

        $this->getRequest()->setMethod(HttpRequest::METHOD_GET);
        $this->dispatch($this->uri . '/redirect_id/' . (int) $rule->getRedirectId());

        $this->assertTrue($this->ruleExists((int) $rule->getRedirectId()));
    }
}

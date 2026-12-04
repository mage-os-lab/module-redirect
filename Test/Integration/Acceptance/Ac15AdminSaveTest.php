<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Message\MessageInterface;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: the form's save uses the validator (the one Validator, §6.3 — the admin adds none
 * of its own), behind MageOS_Redirect::redirect_save, POST only (core's ACL tests run on $uri).
 *
 * §6.14: `save`, POST only; flat fields `redirect_id` (empty = new), `request_path`, `target_type`,
 * `target_path`, `redirect_type`, `not_found_only`, `is_active`, `store_ids[]`, `expires_at`,
 * `comment`; `back` returns to the form; `source` is never read.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminSaveTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect_save';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/save';

    /**
     * @var string|null
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    /**
     * @return void
     */
    public function testAValidRuleIsSaved(): void
    {
        $this->post($this->uri, $this->form(['request_path' => $this->prefix . 'old']));

        $this->assertSessionMessages($this->isEmpty(), MessageInterface::TYPE_ERROR);
        $this->assertRedirect($this->stringContains('mageos_redirect/redirect'));
        $saved = array_values($this->rulesUnder($this->prefix));
        $this->assertCount(1, $saved);
        $this->assertSame($this->prefix . 'new', $saved[0]->getTargetPath());
        $this->assertSame(302, $saved[0]->getRedirectType());
    }

    /**
     * An existing rule is updated in place, not copied.
     *
     * @return void
     */
    public function testAnExistingRuleIsUpdated(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'first']);

        $this->post($this->uri, $this->form([
            'redirect_id'  => (string) $rule->getRedirectId(),
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'second',
        ]));

        $this->assertSessionMessages($this->isEmpty(), MessageInterface::TYPE_ERROR);
        $this->assertSame(
            $this->prefix . 'second',
            $this->rules()->getById((int) $rule->getRedirectId())->getTargetPath()
        );
        $this->assertCount(1, $this->rulesUnder($this->prefix));
    }

    /**
     * What the validator refuses, the form refuses: an error for the merchant, nothing stored.
     *
     * @return void
     */
    public function testTheValidatorRefusesThroughTheForm(): void
    {
        $this->post($this->uri, $this->form([
            'request_path' => $this->prefix . 'loop',
            'target_path'  => $this->prefix . 'loop',
        ]));

        $this->assertSessionMessages($this->logicalNot($this->isEmpty()), MessageInterface::TYPE_ERROR);
        $this->assertSame([], $this->rulesUnder($this->prefix));
    }

    /**
     * Saving is POST only: a GET with the same fields stores nothing.
     *
     * @return void
     */
    public function testAGetStoresNothing(): void
    {
        $this->getRequest()->setMethod(HttpRequest::METHOD_GET);
        $this->getRequest()->setParams($this->form(['request_path' => $this->prefix . 'old']));
        $this->dispatch($this->uri);

        $this->assertSame([], $this->rulesUnder($this->prefix));
    }

    /**
     * A form post for a 302 to this test's `new` path, for all store views, with overrides.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function form(array $fields): array
    {
        return $fields + [
            'target_type'    => 'url',
            'target_path'    => $this->prefix . 'new',
            'redirect_type'  => '302',
            'not_found_only' => '0',
            'is_active'      => '1',
            'store_ids'      => ['0'],
            'comment'        => 'AC-15',
        ];
    }
}

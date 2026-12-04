<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Message\MessageInterface;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;

/**
 * PLAN-I §9 Phase 3b, item 2 and Mark's answer 3: the admin save refuses a 303 — posted, or held by
 * the rule being opened and saved with no type posted — and in the second case the message says
 * the rule holds a hand-written 303.
 *
 * One request per test method.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac3bAdminHandWritten303Test extends AdminTestCase
{
    use PriorityRules;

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
    public function testAPosted303IsRefused(): void
    {
        $this->post($this->uri, $this->form(['request_path' => $this->prefix . 'old', 'redirect_type' => '303']));

        $this->assertSessionMessages($this->logicalNot($this->isEmpty()), MessageInterface::TYPE_ERROR);
        $this->assertSame([], $this->rulesUnder($this->prefix), 'Nothing was stored.');
    }

    /**
     * Opening a rule that holds a 303 and saving it unchanged posts no type: refused, and the message
     * mentions the hand-written 303. The rule is left as it was.
     *
     * @return void
     */
    public function testSavingARuleHoldingA303WithNoTypePostedIsRefused(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'first']);
        $this->writeRedirectTypeDirectly((int) $rule->getRedirectId(), 303);

        $form = $this->form([
            'redirect_id'  => (string) $rule->getRedirectId(),
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'second',
        ]);
        unset($form['redirect_type']);
        $this->post($this->uri, $form);

        $errors = $this->sessionMessageTexts(MessageInterface::TYPE_ERROR);
        $this->assertNotSame([], $errors, 'The save was refused with an error.');
        $text = implode(' | ', $errors);
        $this->assertStringContainsString('303', $text, 'The message mentions the 303.');
        $this->assertStringContainsStringIgnoringCase('hand-written', $text, 'And that it was hand-written.');

        $stored = $this->rules()->getById((int) $rule->getRedirectId());
        $this->assertSame(303, $stored->getRedirectType(), 'The type is untouched.');
        $this->assertSame($this->prefix . 'first', $stored->getTargetPath(), 'So is the target.');
    }

    /**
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
            'comment'        => 'AC-3b',
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;

/**
 * PLAN-I §7 AC-15: the grid's mass delete deletes the rules selected and only those, behind
 * MageOS_Redirect::redirect_delete, POST only (core's ACL tests run on $uri).
 *
 * The selection is posted as core's mass-action filter reads it (`selected`, `namespace`), as
 * MageOS_Faq's mass-action tests post it.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminMassDeleteTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect_delete';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/massDelete';

    /**
     * @var string|null
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    /**
     * @return void
     */
    public function testTheSelectedRulesAreDeleted(): void
    {
        $selected = [$this->numbered(1), $this->numbered(2)];
        $kept     = $this->numbered(3);

        $this->postSelection($this->uri, $selected);

        $this->assertRedirect($this->stringContains('mageos_redirect/redirect'));
        foreach ($selected as $redirectId) {
            $this->assertFalse($this->ruleExists($redirectId), 'Selected rule ' . $redirectId . ' was deleted.');
        }
        $this->assertTrue($this->ruleExists($kept), 'A rule not selected is kept.');
    }

    /**
     * Save a rule and return its ID.
     *
     * @param int $n
     * @return int
     */
    private function numbered(int $n): int
    {
        return (int) $this->rule([
            'request_path' => $this->prefix . 'old-' . $n,
            'target_path'  => $this->prefix . 'new',
        ])->getRedirectId();
    }
}

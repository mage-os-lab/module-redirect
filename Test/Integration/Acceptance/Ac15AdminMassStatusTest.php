<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Message\MessageInterface;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-15: the grid's mass enable and disable change the rules selected and only those,
 * behind MageOS_Redirect::redirect_save, POST only (core's ACL tests run on $uri).
 *
 * §6.14: `massStatus`, POST only, `selected[]` and `namespace=mageos_redirect_listing` (or
 * `excluded[]`), plus `status` 1 or 0; anything else is refused with an error.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminMassStatusTest extends AdminTestCase
{
    /**
     * @var string|null
     */
    protected $resource = 'MageOS_Redirect::redirect_save';

    /**
     * @var string|null
     */
    protected $uri = 'backend/mageos_redirect/redirect/massStatus';

    /**
     * @var string|null
     */
    protected $httpMethod = HttpRequest::METHOD_POST;

    /**
     * @dataProvider statuses
     * @param bool $to
     * @return void
     */
    #[DataProvider('statuses')]
    public function testTheSelectedRulesChangeStatus(bool $to): void
    {
        $selected = [$this->numbered(1, !$to), $this->numbered(2, !$to)];
        $other    = $this->numbered(3, !$to);

        $this->postSelection($this->uri, $selected, ['status' => $to ? '1' : '0']);

        $this->assertRedirect($this->stringContains('mageos_redirect/redirect'));
        foreach ($selected as $redirectId) {
            $this->assertSame($to, $this->rules()->getById($redirectId)->getIsActive(), 'Selected ' . $redirectId);
        }
        $this->assertSame(!$to, $this->rules()->getById($other)->getIsActive(), 'A rule not selected is unchanged.');
    }

    /**
     * §6.14: a status that is neither 1 nor 0 is refused with an error, and nothing changes.
     *
     * @return void
     */
    public function testAnyOtherStatusIsRefused(): void
    {
        $redirectId = $this->numbered(1, true);

        $this->postSelection($this->uri, [$redirectId], ['status' => '7']);

        $this->assertSessionMessages($this->logicalNot($this->isEmpty()), MessageInterface::TYPE_ERROR);
        $this->assertTrue($this->rules()->getById($redirectId)->getIsActive());
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function statuses(): array
    {
        return ['enable' => [true], 'disable' => [false]];
    }

    /**
     * Save a rule with the given status and return its ID.
     *
     * @param int $n
     * @param bool $isActive
     * @return int
     */
    private function numbered(int $n, bool $isActive): int
    {
        return (int) $this->rule([
            'request_path' => $this->prefix . 'old-' . $n,
            'target_path'  => $this->prefix . 'new',
            'is_active'    => $isActive,
        ])->getRedirectId();
    }
}

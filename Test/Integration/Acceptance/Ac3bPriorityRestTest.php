<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §9 Phase 3b, item 1: `sort_order` round-trips through REST, as a scalar int, with the
 * default when left out.
 *
 * The call goes through core's ServiceInputProcessor and ServiceOutputProcessor, as Ac13 does.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bPriorityRestTest extends TestCase
{
    use ManagesRules;

    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac3b-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testSortOrderRoundTripsAsAnInt(): void
    {
        $created = $this->call('save', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [0],
            'sort_order'   => 7,
        ]]);
        $redirectId = (int) $created['redirect_id'];
        $this->keepRule($redirectId);
        $this->assertSame(7, $created['sort_order'], 'In the save response.');

        $fetched = $this->call('getById', ['redirectId' => $redirectId]);
        $this->assertSame(7, $fetched['sort_order'], 'Fetched.');

        $changed                = $fetched;
        $changed['sort_order']  = 3;
        $changed['redirect_id'] = $redirectId;
        $updated                = $this->call('save', ['redirect' => $changed]);
        $this->assertSame(3, $updated['sort_order'], 'After an update.');
        $this->assertSame(3, $this->call('getById', ['redirectId' => $redirectId])['sort_order']);
    }

    /**
     * @return void
     */
    public function testALeftOutSortOrderGetsTheManualDefault(): void
    {
        $created = $this->call('save', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [0],
        ]]);
        $this->keepRule((int) $created['redirect_id']);

        $this->assertSame(0, $created['sort_order']);
    }

    /**
     * @return void
     */
    public function testSortOrderIsAListFieldToo(): void
    {
        $rule = $this->call('save', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [0],
            'sort_order'   => 4,
        ]]);
        $this->keepRule((int) $rule['redirect_id']);

        $builder = Bootstrap::getObjectManager()->create(\Magento\Framework\Api\SearchCriteriaBuilder::class);
        $builder->addFilter('request_path', $this->prefix . 'old', 'eq');
        $list = (array) Bootstrap::getObjectManager()->get(ServiceOutputProcessor::class)->process(
            $this->rules()->getList($builder->create()),
            RedirectRepositoryInterface::class,
            'getList'
        );

        $this->assertSame(4, $list['items'][0]['sort_order'] ?? null);
    }

    /**
     * @param string $method
     * @param array<string, mixed> $input
     * @return mixed
     */
    private function call(string $method, array $input): mixed
    {
        $objectManager = Bootstrap::getObjectManager();
        $arguments     = $objectManager->get(ServiceInputProcessor::class)
            ->process(RedirectRepositoryInterface::class, $method, $input);
        $result        = $objectManager->get(RedirectRepositoryInterface::class)->$method(...$arguments);

        return $objectManager->get(ServiceOutputProcessor::class)
            ->process($result, RedirectRepositoryInterface::class, $method);
    }
}

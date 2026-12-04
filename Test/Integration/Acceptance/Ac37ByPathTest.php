<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-37: REST by path — PUT creates, then updates the same rule; a body whose stores are
 * covered by two rules → 400 naming both; DELETE removes one store from a two-store rule, then
 * deletes the rule with its last store; an unknown path → 404. (L) The view-only token's refusal is
 * Ac13RestAclTest; the live calls are in the live script.
 *
 * As Ac13RestRoundTripTest: arguments through core's ServiceInputProcessor (the DELETE's
 * request_path, store_id and source are query parameters, §5.3 F15), answers through core's
 * ServiceOutputProcessor, errors through core's ErrorProcessor for the HTTP status. Store views A
 * (default) and B (fixture) are used, never 0, so "covering" needs no reading of store 0.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac37ByPathTest extends TestCase
{
    use EntityUrls;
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
        $this->prefix = 'ac37-' . uniqid() . '/';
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
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testPutCreatesThenUpdatesTheSameRuleReplacingItsStores(): void
    {
        [$storeA, $storeB] = [$this->storeA(), $this->fixtureId('store_b')];

        $created = $this->call('saveByPath', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'first',
            'store_ids'    => [$storeA, $storeB],
        ]]);
        $redirectId = (int) $created['redirect_id'];
        $this->keepRule($redirectId);

        $updated = $this->call('saveByPath', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'second',
            'store_ids'    => [$storeB],
        ]]);

        $this->assertSame($redirectId, (int) $updated['redirect_id'], 'The same rule was updated.');
        $rule = $this->rules()->getById($redirectId);
        $this->assertSame($this->prefix . 'second', $rule->getTargetPath());
        $this->assertSame([$storeB], array_map('intval', $rule->getStoreIds()), 'Its store views were replaced.');
        $this->assertCount(1, $this->rulesUnder($this->prefix), 'No second rule.');
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testABodyCoveredByTwoRulesIsA400NamingBoth(): void
    {
        [$storeA, $storeB] = [$this->storeA(), $this->fixtureId('store_b')];
        $onA = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => 'a', 'store_ids' => [$storeA]]);
        $onB = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => 'b', 'store_ids' => [$storeB]]);

        try {
            $this->call('saveByPath', ['redirect' => [
                'request_path' => $this->prefix . 'old',
                'target_path'  => $this->prefix . 'both',
                'store_ids'    => [$storeA, $storeB],
            ]]);
            $this->fail('A body covered by two rules was saved.');
        } catch (InputException $exception) {
            $masked = Bootstrap::getObjectManager()->get(ErrorProcessor::class)->maskException($exception);
            // Core's REST returns the message as a template ("… rules %3 …") and the values as the
            // exception's parameters (the response's "parameters"), so the IDs are looked for in both.
            $parts = [$masked->getMessage()];
            foreach ((array) $masked->getDetails() as $detail) {
                $parts[] = \is_scalar($detail) ? (string) $detail : json_encode($detail);
            }
            foreach ((array) $masked->getErrors() as $error) {
                $parts[] = $error->getMessage();
                $parts[] = json_encode($error instanceof LocalizedException ? $error->getParameters() : []);
            }
            $parts[] = json_encode($exception->getParameters());
            $text    = implode(' ', $parts);
            $this->assertSame(400, $masked->getHttpCode());
            $this->assertMatchesRegularExpression('/\b' . (int) $onA->getRedirectId() . '\b/', $text);
            $this->assertMatchesRegularExpression('/\b' . (int) $onB->getRedirectId() . '\b/', $text);
        }
        $this->assertSame('a', $this->rules()->getById((int) $onA->getRedirectId())->getTargetPath());
        $this->assertSame('b', $this->rules()->getById((int) $onB->getRedirectId())->getTargetPath());
    }

    /**
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testDeleteRemovesOneStoreThenTheRuleWithItsLastStore(): void
    {
        [$storeA, $storeB] = [$this->storeA(), $this->fixtureId('store_b')];
        $rule = $this->rule([
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [$storeA, $storeB],
        ]);
        $redirectId = (int) $rule->getRedirectId();

        $this->assertTrue($this->call('deleteByPath', [
            'request_path' => $this->prefix . 'old',
            'store_id'     => (string) $storeA,
            'source'       => RedirectInterface::SOURCE_MANUAL,
        ]));
        $this->assertSame([$storeB], array_map('intval', $this->rules()->getById($redirectId)->getStoreIds()));

        $this->assertTrue($this->call('deleteByPath', [
            'request_path' => $this->prefix . 'old',
            'store_id'     => (string) $storeB,
        ]), 'source defaults to manual.');
        try {
            $this->rules()->getById($redirectId);
            $this->fail('The rule outlived its last store view.');
        } catch (NoSuchEntityException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return void
     */
    public function testDeletingAnUnknownPathIsA404(): void
    {
        try {
            $this->call('deleteByPath', [
                'request_path' => $this->prefix . 'never',
                'store_id'     => (string) $this->storeA(),
            ]);
            $this->fail('Deleting an unknown path succeeded.');
        } catch (NoSuchEntityException $exception) {
            $masked = Bootstrap::getObjectManager()->get(ErrorProcessor::class)->maskException($exception);
            $this->assertSame(404, $masked->getHttpCode());
        }
    }

    /**
     * Call a repository method as REST does.
     *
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

    /**
     * The default store view's ID.
     *
     * @return int
     */
    private function storeA(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }
}

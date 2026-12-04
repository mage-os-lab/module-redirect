<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Cron\ExpireRules;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Test\Integration\Fixture\CrossesRequestBoundaries;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Test\Integration\Fixture\RulesChangedSpy;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-38: expiry — the job deactivates a rule whose date has passed, leaves the others, and
 * emits one change event; re-activating with a new date works; REST and CSV round-trip the field.
 *
 * The job is run by calling Cron\ExpireRules::execute(), never through cron (§4.3). The validator
 * refuses a date that isn't in the future, so a rule is saved with a future expires_at and then moved
 * into the past by a resource-model write, as an hour passing would. The change events are counted
 * by an observer added for this test only (Fixture\RulesChangedSpy). The CSV round trip of
 * expires_at is Ac16ImportExportTest's.
 *
 * @magentoAppArea crontab
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac38ExpiryTest extends TestCase
{
    use CrossesRequestBoundaries;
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
        $this->prefix = 'ac38-' . uniqid() . '/';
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
    public function testTheJobDeactivatesAPassedRuleLeavesTheOthersAndEmitsOneEvent(): void
    {
        $passed = $this->expiringRule('passed', '+1 day');
        $this->moveExpiryTo($passed, '-1 hour');
        $later    = $this->expiringRule('later', '+30 days');
        $never    = $this->rule(['request_path' => $this->prefix . 'never', 'target_path' => $this->prefix . 'new']);
        $inactive = $this->expiringRule('inactive', '+1 day', false);
        $this->moveExpiryTo($inactive, '-1 hour');

        $spy = RulesChangedSpy::listen();
        Bootstrap::getObjectManager()->create(ExpireRules::class)->execute();

        $this->assertFalse($this->reload($passed)->getIsActive(), 'The passed rule is deactivated.');
        $this->assertTrue($this->reload($later)->getIsActive(), 'A rule expiring later stays active.');
        $this->assertTrue($this->reload($never)->getIsActive(), 'A rule without expiry stays active.');
        $this->assertFalse($this->reload($inactive)->getIsActive(), 'An inactive rule stays inactive.');

        $events = $spy->received();
        $this->assertCount(1, $events, 'One change event for the run.');
        // Only this test's rules are looked at: another test's leftover could expire in the same run.
        $mine    = array_map('intval', [
            $passed->getRedirectId(),
            $later->getRedirectId(),
            $never->getRedirectId(),
            $inactive->getRedirectId(),
        ]);
        $changes = array_values(array_filter(
            $events[0]->getChanges(),
            static fn (array $change): bool => \in_array((int) $change['redirect_id'], $mine, true)
        ));
        $listed = array_map('intval', array_column($changes, 'redirect_id'));
        $this->assertSame([(int) $passed->getRedirectId()], $listed, 'It lists the rule.');
        $this->assertTrue($changes[0]['before']['is_active'] ?? null, 'Before: active.');
        $this->assertFalse($changes[0]['after']['is_active'] ?? null, 'After: inactive.');
    }

    /**
     * A deactivated rule is reactivated with a new date and serves again.
     *
     * @return void
     */
    public function testAnExpiredRuleIsReactivatedWithANewDate(): void
    {
        $rule = $this->expiringRule('passed', '+1 day');
        $this->moveExpiryTo($rule, '-1 hour');
        Bootstrap::getObjectManager()->create(ExpireRules::class)->execute();
        $this->assertNull($this->match($this->prefix . 'passed'), 'Expired: no longer served.');

        $newDate  = gmdate('Y-m-d H:i:s', strtotime('+7 days'));
        $expired  = $this->reload($rule);
        $expired->setIsActive(true);
        $expired->setExpiresAt($newDate);
        $this->rules()->save($expired);

        $reactivated = $this->reload($rule);
        $this->assertTrue($reactivated->getIsActive());
        $this->assertSame($newDate, $reactivated->getExpiresAt());
        $this->assertSame((int) $rule->getRedirectId(), $this->match($this->prefix . 'passed')?->getRedirectId());
    }

    /**
     * expires_at goes in and comes back unchanged over REST, as UTC Y-m-d H:i:s; null clears it.
     *
     * @return void
     */
    public function testRestRoundTripsTheField(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $date          = gmdate('Y-m-d H:i:s', strtotime('+10 days'));
        $input         = $objectManager->get(ServiceInputProcessor::class);
        $output        = $objectManager->get(ServiceOutputProcessor::class);

        [$redirect] = $input->process(RedirectRepositoryInterface::class, 'save', ['redirect' => [
            'request_path' => $this->prefix . 'rest',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [0],
            'expires_at'   => $date,
        ]]);
        $saved = $this->rules()->save($redirect);
        $this->keepRule((int) $saved->getRedirectId());
        $fetched = $output->process(
            $this->rules()->getById((int) $saved->getRedirectId()),
            RedirectRepositoryInterface::class,
            'getById'
        );
        $this->assertSame($date, $fetched['expires_at'] ?? null);

        $fetched['expires_at'] = null;
        [$cleared] = $input->process(RedirectRepositoryInterface::class, 'save', ['redirect' => $fetched]);
        $this->rules()->save($cleared);
        $this->assertNull($this->reload($saved)->getExpiresAt(), 'Sent back as null, the date is cleared.');
    }

    /**
     * Save an always-apply rule that expires at a time relative to now.
     *
     * @param string $name
     * @param string $relative strtotime() text, in the future
     * @param bool $isActive
     * @return RedirectInterface
     */
    private function expiringRule(string $name, string $relative, bool $isActive = true): RedirectInterface
    {
        return $this->rule([
            'request_path' => $this->prefix . $name,
            'target_path'  => $this->prefix . 'new',
            'is_active'    => $isActive,
            'expires_at'   => gmdate('Y-m-d H:i:s', (int) strtotime($relative)),
        ]);
    }

    /**
     * Write a rule's expires_at straight through its resource model, past the validator.
     *
     * ResourceModel\Redirect::save() runs no Validator and writes the store links from the model's
     * data, kept when the model comes from getById() (B1 confirmed). A test-only path, like the grid
     * test's Expired rule.
     *
     * @param RedirectInterface $rule
     * @param string $relative strtotime() text, in the past
     * @return void
     */
    private function moveExpiryTo(RedirectInterface $rule, string $relative): void
    {
        $date  = gmdate('Y-m-d H:i:s', (int) strtotime($relative));
        $model = $this->reload($rule);
        $model->setExpiresAt($date);
        Bootstrap::getObjectManager()->get(RedirectResource::class)->save($model);

        $moved = $this->reload($rule);
        $this->assertSame($date, $moved->getExpiresAt(), 'The expiry was moved into the past.');
        $this->assertSame($this->storeKey($rule), $this->storeKey($moved), 'Its store views were kept.');
    }

    /**
     * The rule as stored now.
     *
     * @param RedirectInterface $rule
     * @return RedirectInterface
     */
    private function reload(RedirectInterface $rule): RedirectInterface
    {
        return $this->rules()->getById((int) $rule->getRedirectId());
    }

    /**
     * Ask the matcher in the default store view, as a new request would.
     *
     * @param string $path
     * @return MatchResultInterface|null
     */
    private function match(string $path): ?MatchResultInterface
    {
        $this->endRequest();
        $objectManager = Bootstrap::getObjectManager();

        return $objectManager->get(RedirectMatcherInterface::class)->match(
            $path,
            '',
            (int) $objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId(),
            RedirectMatcherInterface::STAGE_ALWAYS
        );
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\Event\Config\Data as EventConfigData;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\RulesChange;

/**
 * Records every mageos_redirect_rules_changed event, whoever dispatches it.
 *
 * listen() adds this observer to the event configuration of the running test only, through the
 * merged config data the event manager reads (its scope is loaded first, so a later area load merges
 * around it). Nothing in the module is replaced or doubled: the save, bulk and expiry paths dispatch
 * as they always do, and this counts what arrives. The test needs application isolation, so the
 * addition goes with the object manager at the end of the test.
 */
class RulesChangedSpy implements ObserverInterface
{
    private const OBSERVER_NAME = 'mageos_redirect_acceptance_rules_changed_spy';

    /**
     * The payloads received, in order.
     *
     * @var RulesChange[]|null
     */
    private ?array $received = [];

    /**
     * Add the spy to the event configuration and return the shared instance the event manager calls.
     *
     * @return self
     */
    public static function listen(): self
    {
        $objectManager = Bootstrap::getObjectManager();
        $configData    = $objectManager->get(EventConfigData::class);
        $configData->get(RulesChange::EVENT_NAME);
        $configData->merge([
            RulesChange::EVENT_NAME => [
                self::OBSERVER_NAME => ['instance' => self::class, 'name' => self::OBSERVER_NAME],
            ],
        ]);
        $spy = $objectManager->get(self::class);
        $spy->forget();

        return $spy;
    }

    /**
     * Keep the event's payload.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $change = $observer->getEvent()->getData(RulesChange::EVENT_KEY);
        if (!$change instanceof RulesChange) {
            throw new \UnexpectedValueException(\sprintf(
                '%s was dispatched without a %s under "%s".',
                RulesChange::EVENT_NAME,
                RulesChange::class,
                RulesChange::EVENT_KEY
            ));
        }
        $this->received[] = $change;
    }

    /**
     * The payloads received since listen() or forget().
     *
     * @return RulesChange[]
     */
    public function received(): array
    {
        return $this->received ?? [];
    }

    /**
     * Drop what was received so far, to count only what follows.
     *
     * @return void
     */
    public function forget(): void
    {
        $this->received = [];
    }
}

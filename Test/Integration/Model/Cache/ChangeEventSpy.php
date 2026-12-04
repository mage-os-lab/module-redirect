<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Cache;

use Magento\Framework\Event\Config\Data as EventConfigData;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\RulesChange;

/**
 * Records every `mageos_redirect_rules_changed` event, however it was dispatched.
 *
 * listen() adds this observer to the running test's event configuration (the merged data the
 * event manager reads; its scope is loaded first, so a later load merges around it). Nothing in the
 * module is replaced: saves and bulk work dispatch as they always do, and this counts what arrives.
 * The test needs application isolation, so the addition goes with the object manager afterwards.
 */
class ChangeEventSpy implements ObserverInterface
{
    private const NAME = 'mageos_redirect_b3_change_event_spy';

    /**
     * The changes received, in order.
     *
     * @var RulesChange[]|null
     */
    private ?array $received = [];

    /**
     * Start recording; returns the instance the event manager calls.
     *
     * @return self
     */
    public static function listen(): self
    {
        $objectManager = Bootstrap::getObjectManager();
        $config        = $objectManager->get(EventConfigData::class);
        $config->get(RulesChange::EVENT_NAME);
        $config->merge([
            RulesChange::EVENT_NAME => [self::NAME => ['instance' => self::class, 'name' => self::NAME]],
        ]);
        $spy           = $objectManager->get(self::class);
        $spy->received = [];

        return $spy;
    }

    /**
     * Keep the event's change.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $change = $observer->getEvent()->getData(RulesChange::EVENT_KEY);
        if (!$change instanceof RulesChange) {
            throw new \UnexpectedValueException(RulesChange::EVENT_NAME . ' was dispatched without a change.');
        }
        $this->received[] = $change;
    }

    /**
     * The changes received since listen().
     *
     * @return RulesChange[]
     */
    public function received(): array
    {
        return $this->received ?? [];
    }
}

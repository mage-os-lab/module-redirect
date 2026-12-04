<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Cache;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\RulesChange;

/**
 * Turns a single rule save or delete into one `mageos_redirect_rules_changed` event.
 *
 * On `mageos_redirect_save_commit_after` and `mageos_redirect_delete_commit_after`: once the change
 * is committed, so nothing reacts to a write that is rolled back. The rule's resource model has left
 * the change on the rule (RulesChange::MODEL_DATA_KEY: the rule before and after, read from the
 * database, PLAN-I §6.13); Model\Cache\ChangeBuffer dispatches it, or holds it for one event at the
 * end of a bulk operation.
 *
 * @phpstan-import-type RuleChange from RulesChange
 */
class DispatchRulesChanged implements ObserverInterface
{
    /**
     * @param ChangeBuffer $changeBuffer
     */
    public function __construct(
        private readonly ChangeBuffer $changeBuffer
    ) {
    }

    /**
     * Report the committed change.
     *
     * A save or delete that reaches here without its change was written past the resource model
     * that records it, so nothing downstream (the rule cache, cached pages, the sitemaps) would hear
     * of it. That is a defect, and it fails loudly rather than being skipped.
     *
     * @param Observer $observer
     * @throws \LogicException The rule carries no change
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $redirect = $observer->getEvent()->getData('redirect');
        $change   = $redirect instanceof DataObject ? $redirect->getData(RulesChange::MODEL_DATA_KEY) : null;
        if (!\is_array($change)
            || !isset($change['redirect_id'])
            || !\array_key_exists('before', $change)
            || !\array_key_exists('after', $change)
        ) {
            throw new \LogicException(\sprintf(
                'MageOS_Redirect: redirect rule %s was saved or deleted without its change under "%s"; '
                . 'the resource model records it, so the rule was written some other way.',
                $redirect instanceof DataObject ? (string) $redirect->getId() : '(none)',
                RulesChange::MODEL_DATA_KEY
            ));
        }

        /** @phpstan-var RuleChange $change */
        $this->changeBuffer->record($change);
    }
}

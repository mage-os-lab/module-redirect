<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Cache;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\Cache\PagePurger;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\RulesChange;
use Psr\Log\LoggerInterface;

/**
 * Cleans the rule cache and purges cached pages an always-apply rule now covers.
 *
 * On `mageos_redirect_rules_changed`, which every change ends in — a save or delete, a bulk
 * operation, an expiry run.
 *
 * The whole "Redirect Rules" cache type is cleaned: its entries (compiled patterns, whether a store
 * view has any active rule) are per store view and stage, and a change can touch any of them, so
 * there is no narrower clean worth its bookkeeping. Rules change rarely next to how often they are
 * read; one rebuild per change is the price.
 */
class CleanAfterRulesChanged implements ObserverInterface
{
    /**
     * @param RedirectRules $rulesCache
     * @param PagePurger $pagePurger
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RedirectRules $rulesCache,
        private readonly PagePurger $pagePurger,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Clean the rule cache, write a fresh generation token, then purge the redirected pages.
     *
     * The pages purged are those the change has started redirecting. The token tells a PatternIndex
     * build that read the database before this change not to save its entry after the clean. A purge
     * that fails is logged and not rethrown: the rule change is
     * already committed and the rule cache already clean, so reporting the save as failed would be
     * wrong; the pages that were not purged expire or are cleared by refreshing Page Cache.
     *
     * @param Observer $observer
     * @throws \LogicException The event carries no change
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $change = $observer->getEvent()->getData(RulesChange::EVENT_KEY);
        if (!$change instanceof RulesChange) {
            // Model\Cache\ChangeBuffer dispatches every one of these events with a change; one
            // without is a defect in whatever dispatched it.
            throw new \LogicException(\sprintf(
                'MageOS_Redirect: %s was dispatched without a %s under "%s".',
                RulesChange::EVENT_NAME,
                RulesChange::class,
                RulesChange::EVENT_KEY
            ));
        }

        $this->rulesCache->clean();
        $this->rulesCache->save(bin2hex(random_bytes(8)), RedirectRules::GENERATION_KEY);
        try {
            $this->pagePurger->purge($change);
        } catch (\Throwable $failure) {
            $paths = [];
            foreach ($change->getChanges() as $entry) {
                $state = $entry['after'] ?? $entry['before'];
                if ($state !== null) {
                    $paths[] = $state['request_path'];
                }
            }
            $this->logger->error(
                'MageOS_Redirect: the cached pages for a redirect rule change could not be purged: '
                . $failure->getMessage() . ' The rules are saved; refresh Page Cache under System > Cache '
                . 'Management to make the affected URLs redirect now.',
                ['exception' => $failure, 'paths' => $paths]
            );
        }
    }
}

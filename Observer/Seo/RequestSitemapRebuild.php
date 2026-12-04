<?php

declare(strict_types=1);

namespace MageOS\Redirect\Observer\Seo;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Redirect\Model\RulesChange;
use MageOS\Seo\Api\Sitemap\RebuildRequesterInterface;
use Psr\Log\LoggerInterface;

/**
 * Asks MageOS_Seo to rebuild its sitemaps when the set of redirected live URLs changes.
 *
 * On `mageos_redirect_rules_changed`. Seo watches products, categories and CMS pages, not our
 * rules, so without this a sitemap keeps listing a URL after a rule starts redirecting it, and
 * leaves out one after its rule goes, until the next unrelated rebuild.
 *
 * One request per event, however many rules it holds: a rebuild rewrites every file, so a bulk
 * import must not ask once per row. Only a change that alters which live URLs redirect asks
 * (RulesChange::affectsAlwaysApplyRules()): a new target, a 404-only rule or an automatic one
 * changes no sitemap. Seo queues the request and returns at once.
 */
class RequestSitemapRebuild implements ObserverInterface
{
    /**
     * @param RebuildRequesterInterface $rebuildRequester
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RebuildRequesterInterface $rebuildRequester,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Request a rebuild of every sitemap type when always-apply rules changed.
     *
     * A request that fails is logged and not rethrown: the rule change is already committed, so
     * reporting the save as failed would be wrong, and the cache observer on the same event does
     * likewise for the purge. The sitemaps then wait for their next scheduled generation.
     *
     * @param Observer $observer
     * @throws \LogicException The event carries no change
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $change = $observer->getEvent()->getData(RulesChange::EVENT_KEY);
        if (!$change instanceof RulesChange) {
            // Whatever dispatched the event without a change is defective; the cache observer on
            // the same event throws the same, so the failure stays loud.
            throw new \LogicException(\sprintf(
                'MageOS_Redirect: %s was dispatched without a %s under "%s".',
                RulesChange::EVENT_NAME,
                RulesChange::class,
                RulesChange::EVENT_KEY
            ));
        }
        if (!$change->affectsAlwaysApplyRules()) {
            return;
        }
        try {
            $this->rebuildRequester->request(RebuildRequesterInterface::ALL_TYPES);
        } catch (\Throwable $failure) {
            $this->logger->error(
                'MageOS_Redirect: MageOS_Seo could not be asked to rebuild its sitemaps: '
                . $failure->getMessage() . ' The rules are saved; the sitemaps will not reflect them '
                . 'until their next scheduled generation.',
                ['exception' => $failure]
            );
        }
    }
}

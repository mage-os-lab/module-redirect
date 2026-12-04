<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Expiry;

use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\ResourceModel\Expiry;
use MageOS\Redirect\Model\RulesChange;

/**
 * Deactivates the active redirect rules whose expiry time has passed (PLAN-I §6.11).
 *
 * Rules are deactivated, not deleted: the change is reversible, and the grid's Expired filter finds
 * them. It works in batches of BATCH_SIZE with one UPDATE each, and the whole run ends in one
 * `mageos_redirect_rules_changed`, so the rule cache, the page purge and the sitemap rebuild each
 * run once however many rules expired.
 *
 * The event goes through ChangeBuffer::collect() and record() rather than being dispatched here: the
 * buffer already does what a run needs (one event for many entries, none for none, and if a later
 * batch fails, an event for the batches already committed before the failure is rethrown), and a
 * second copy of that logic would be the one that drifts.
 *
 * The clock is read once, at the start. Rules that fall due during the run wait for the next one,
 * which also guarantees the run ends.
 *
 * @phpstan-import-type RuleChange from RulesChange
 */
class Deactivator
{
    public const BATCH_SIZE = 500;

    /**
     * @param Expiry $expiry
     * @param ChangeBuffer $changeBuffer
     * @param DateTime $dateTime
     */
    public function __construct(
        private readonly Expiry $expiry,
        private readonly ChangeBuffer $changeBuffer,
        private readonly DateTime $dateTime
    ) {
    }

    /**
     * Deactivate every active rule that is past its expiry time, and report the change once.
     *
     * Nothing due: no write and no event.
     *
     * @throws \Throwable A batch failed; earlier batches stay deactivated and are reported
     * @return int How many rules were deactivated
     */
    public function deactivate(): int
    {
        $now = (string) $this->dateTime->gmtDate();

        return (int) $this->changeBuffer->collect(function () use ($now): int {
            $total = 0;
            while (($due = $this->expiry->fetchDue($now, self::BATCH_SIZE)) !== []) {
                $redirectIds = array_keys($due);
                $affected    = $this->expiry->deactivate($redirectIds, $now);
                if ($affected === 0) {
                    // Every rule in the batch was changed by someone else between the read and the
                    // write. Stopping guards against re-reading rows the write can't touch.
                    break;
                }
                // A rule renewed inside that window is reported too: a spurious entry only costs one
                // extra cache clean, while a missing one would leave a stale cache.
                foreach ($due as $redirectId => $state) {
                    $this->changeBuffer->record([
                        'redirect_id' => $redirectId,
                        'before'      => $state,
                        'after'       => [...$state, 'is_active' => false],
                    ]);
                }
                $total += $affected;
            }

            return $total;
        });
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Hit;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\ResourceModel\Hit;

/**
 * Counts responses served from redirect rules (PLAN-I §6.11).
 *
 * With `count_hits` off for the store view it does nothing and runs no query. Otherwise it makes one
 * write and no read (ResourceModel\Hit::increment()).
 *
 * Callers do not check the switch and do not catch: this class owns both (PLAN-I §6.13). A counter
 * must never break a redirect, so every failure is caught here. It is logged at critical rather than
 * swallowed, because a counter that silently stops would look like a rule nobody visits, which is
 * exactly what the counts are read for. At most once per rule per hour (Log\Throttle), so a database
 * fault can't flood the log through a redirect URL.
 */
class Recorder implements HitRecorderInterface, ResetAfterRequestInterface
{
    /**
     * The rule and store view pairs already counted in this request.
     *
     * HitRecorderInterface promises one count per response: a GraphQL request that asks `route` for
     * the same URL under several aliases is one response, and counts once.
     *
     * @var array<string, true>
     */
    private array $recorded = [];

    /**
     * @param Config $config
     * @param Hit $hit
     * @param DateTime $dateTime
     * @param Throttle $throttle Logs a failed write at `critical`, once per rule per hour
     */
    public function __construct(
        private readonly Config $config,
        private readonly Hit $hit,
        private readonly DateTime $dateTime,
        private readonly Throttle $throttle
    ) {
    }

    /**
     * Count one response served from the rule in the store view, if counting is on there.
     *
     * Never throws.
     *
     * @param int $redirectId
     * @param int $storeId The store view that served the response
     * @return void
     */
    public function record(int $redirectId, int $storeId): void
    {
        $key = $storeId . ':' . $redirectId;
        if (isset($this->recorded[$key])) {
            return;
        }
        $this->recorded[$key] = true;
        try {
            if (!$this->config->isHitCountingEnabled($storeId)) {
                return;
            }
            $this->hit->increment($redirectId, $storeId, (string) $this->dateTime->gmtDate());
        } catch (\Throwable $failure) {
            $this->throttle->critical(
                $redirectId,
                'MageOS_Redirect: a hit on redirect rule ' . $redirectId . ' in store view ' . $storeId
                . ' could not be counted; the redirect was served regardless: ' . $failure->getMessage(),
                ['store_id' => $storeId, 'exception' => $failure]
            );
        }
    }

    /**
     * Forget what this request counted, so a long-lived worker's next request counts again.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->recorded = [];
    }
}

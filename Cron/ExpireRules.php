<?php

declare(strict_types=1);

namespace MageOS\Redirect\Cron;

use MageOS\Redirect\Model\Expiry\Deactivator;
use Psr\Log\LoggerInterface;

/**
 * Deactivates redirect rules whose expiry time has passed (PLAN-I §6.11).
 *
 * Runs hourly (etc/crontab.xml). Matching never reads the clock, so a rule can keep serving for up
 * to an hour past its date; that is what keeps the rule cache independent of time.
 */
class ExpireRules
{
    /**
     * @param Deactivator $deactivator
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Deactivator $deactivator,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run the expiry and log how many rules it deactivated.
     *
     * A failure is not caught: cron records the job as failed, which is where an operator looks.
     *
     * @throws \Throwable
     * @return void
     */
    public function execute(): void
    {
        $count = $this->deactivator->deactivate();
        $this->logger->info(
            'MageOS_Redirect: expiry run deactivated ' . $count . ' redirect rule' . ($count === 1 ? '' : 's')
            . '.'
        );
    }
}

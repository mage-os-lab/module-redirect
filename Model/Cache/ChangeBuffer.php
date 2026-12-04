<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Cache;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use MageOS\Redirect\Model\RulesChange;
use Psr\Log\LoggerInterface;

/**
 * Turns rule changes into `mageos_redirect_rules_changed` events: one per change, or one for a whole
 * bulk operation.
 *
 * Every saved or deleted rule reaches record() (through Observer\Cache\DispatchRulesChanged). Outside
 * collect() that dispatches one event at once. Inside collect() the changes are held, and one event
 * carries them all when the work ends — so an import or a mass action of a thousand rules cleans the
 * rule cache, purges pages and requests a sitemap rebuild once, not a thousand times.
 *
 * Usage, for anything that saves or deletes many rules:
 *
 *     $this->changeBuffer->collect(function () use ($rules): void {
 *         foreach ($rules as $rule) {
 *             $this->repository->save($rule);
 *         }
 *     });
 *
 * Don't wrap the work in a transaction of your own: a save's change is recorded when its commit
 * callbacks run, which is at the outermost commit. Committed after collect() has returned, every
 * save would dispatch its own event.
 *
 * Request-scoped: a long-lived worker resets it after every request, so an interrupted collect()
 * can never hold back the next request's changes.
 *
 * @phpstan-import-type RuleChange from RulesChange
 */
class ChangeBuffer implements ResetAfterRequestInterface
{
    /**
     * Whether a collect() is running.
     *
     * @var bool
     */
    private bool $collecting = false;

    /**
     * Changes held until the outermost collect() ends.
     *
     * @var mixed[]
     * @phpstan-var list<RuleChange>
     */
    private array $changes = [];

    /**
     * @param EventManagerInterface $eventManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EventManagerInterface $eventManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run work that saves or deletes rules, and dispatch one event for all of it at the end.
     *
     * A collect() inside another joins it: only the outermost one dispatches. No change, no event.
     * If the work throws, the changes already committed are dispatched (those rules did change), then
     * the exception is rethrown as it was.
     *
     * @template T
     * @param callable $work
     * @phpstan-param callable(): T $work
     * @throws \Throwable Whatever the work threw
     * @return mixed What the work returned
     * @phpstan-return T
     */
    public function collect(callable $work): mixed
    {
        if ($this->collecting) {
            return $work();
        }

        $this->collecting = true;
        try {
            $result = $work();
        } catch (\Throwable $failure) {
            $this->flushAfter($failure);
            throw $failure;
        }
        $this->flush();

        return $result;
    }

    /**
     * Report one rule's change: dispatched at once, or held while a collect() runs.
     *
     * @param mixed[] $change
     * @phpstan-param RuleChange $change
     * @return void
     */
    public function record(array $change): void
    {
        if ($this->collecting) {
            $this->changes[] = $change;
            return;
        }
        $this->dispatch([$change]);
    }

    /**
     * Drop anything held between requests.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->collecting = false;
        $this->changes    = [];
    }

    /**
     * End the collect(): dispatch what it held.
     *
     * Collecting stops before the event goes out, so a rule saved by one of its observers is
     * reported on its own instead of being held by a buffer nobody will flush.
     *
     * @return void
     */
    private function flush(): void
    {
        $changes          = $this->changes;
        $this->changes    = [];
        $this->collecting = false;
        if ($changes !== []) {
            $this->dispatch($changes);
        }
    }

    /**
     * End a collect() whose work threw: dispatch what it held.
     *
     * The work's exception is the cause, and the one the caller sees. If the dispatch fails too,
     * that failure is logged rather than thrown, so it can't replace the cause.
     *
     * @param \Throwable $failure
     * @return void
     */
    private function flushAfter(\Throwable $failure): void
    {
        try {
            $this->flush();
        } catch (\Throwable $dispatchFailure) {
            $this->logger->critical(
                'MageOS_Redirect: a bulk change failed, and the rule changes it had already committed '
                . 'could not be dispatched either; the rule cache and cached pages may be stale until '
                . 'the next change: ' . $dispatchFailure->getMessage(),
                ['exception' => $dispatchFailure, 'cause' => $failure]
            );
        }
    }

    /**
     * Dispatch one change event.
     *
     * @param mixed[] $changes
     * @phpstan-param list<RuleChange> $changes
     * @return void
     */
    private function dispatch(array $changes): void
    {
        $this->eventManager->dispatch(
            RulesChange::EVENT_NAME,
            [RulesChange::EVENT_KEY => new RulesChange($changes)]
        );
    }
}

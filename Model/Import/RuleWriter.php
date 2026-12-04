<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use Psr\Log\LoggerInterface;

/**
 * Executes a Plan through the repository, so every rule passes the same validation and the same save
 * events as a rule saved in the admin.
 *
 * The whole import runs inside one ChangeBuffer::collect(), so it ends in a single
 * `mageos_redirect_rules_changed` event: one rule-cache clean, one page purge, one sitemap rebuild.
 * No transaction wraps it, deliberately: a rule's change is announced when its own save commits, and
 * a transaction around the lot would announce every change after collect() had returned. The plan was
 * checked in full beforehand, so a failure here means the data changed in between; the message says
 * how far the import got.
 *
 * Order: deletions, then updates, then creations, so a Replace row never meets the rule it replaces.
 */
class RuleWriter
{
    /**
     * @param RedirectRepositoryInterface $repository
     * @param RuleBuilder $ruleBuilder
     * @param ChangeBuffer $changeBuffer
     * @param LoggerInterface $logger Where a failure's real cause goes, instead of into the admin's message
     */
    public function __construct(
        private readonly RedirectRepositoryInterface $repository,
        private readonly RuleBuilder $ruleBuilder,
        private readonly ChangeBuffer $changeBuffer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Write the plan.
     *
     * @param Plan $plan A plan without problems
     * @throws LocalizedException A write failed; some rules before it were already written
     * @return int[] The counts: `created`, `updated`, `deleted` and `unchanged`
     * @phpstan-return array{created: int, updated: int, deleted: int, unchanged: int}
     */
    public function write(Plan $plan): array
    {
        /** @var int[] $counts */
        $counts = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'unchanged' => 0];

        $this->changeBuffer->collect(function () use ($plan, &$counts): void {
            foreach ($plan->deleteIds as $ruleId) {
                $this->step($counts, null, function () use ($ruleId): void {
                    $this->repository->deleteById($ruleId);
                }, 'deleted');
            }
            foreach ($plan->updates as $ruleId => $row) {
                $this->step($counts, $row, function () use ($ruleId, $row, &$counts): void {
                    $rule = $this->repository->getById($ruleId);
                    if (!$this->ruleBuilder->differs($rule, $row)) {
                        $counts['unchanged']++;
                        $counts['updated']--;

                        return;
                    }
                    $this->ruleBuilder->apply($rule, $row);
                    $this->repository->save($rule);
                }, 'updated');
            }
            foreach ($plan->creates as $row) {
                $this->step($counts, $row, function () use ($row): void {
                    $this->repository->save($this->ruleBuilder->build($row));
                }, 'created');
            }
        });

        return [
            'created'   => $counts['created'],
            'updated'   => $counts['updated'],
            'deleted'   => $counts['deleted'],
            'unchanged' => $counts['unchanged'],
        ];
    }

    /**
     * Run one write, count it, and say how far the import got if it fails.
     *
     * @param int[] $counts
     * @param Row|null $row The row being written; null for a deletion
     * @param callable $write
     * @param string $count Which count the write adds to
     * @throws LocalizedException
     * @return void
     */
    private function step(array &$counts, ?Row $row, callable $write, string $count): void
    {
        try {
            $counts[$count]++;
            $write();
        } catch (\Exception $e) {
            $counts[$count]--;
            $this->logger->error(
                'MageOS_Redirect import write failed' . ($row === null ? '' : ' at row ' . $row->number()) . ': '
                . $e->getMessage(),
                ['exception' => $e]
            );
            throw new LocalizedException(
                __(
                    'The import stopped%1 after %2 created, %3 updated and %4 deleted rules were written: %5'
                    . ' Those changes are saved; fix the cause and import the file again.',
                    $row === null ? '' : __(' at row %1', $row->number())->render(),
                    $counts['created'],
                    $counts['updated'],
                    $counts['deleted'],
                    $this->reason($e)
                ),
                $e
            );
        }
    }

    /**
     * What the admin may read about a failed write.
     *
     * The Validator's refusal (an InputException) and a rule that has gone (NoSuchEntityException) are
     * written for admins and say what to change. Anything else is a fault, whose message can carry
     * SQL, table names or paths, so it is replaced by a generic text; the cause is in the log and in
     * the thrown exception's previous.
     *
     * @param \Exception $e
     * @return string
     */
    private function reason(\Exception $e): string
    {
        if ($e instanceof InputException) {
            $messages = [];
            foreach ($e->getErrors() as $error) {
                $messages[] = $error->getMessage();
            }

            return implode(' ', $messages !== [] ? $messages : [$e->getMessage()]);
        }
        if ($e instanceof NoSuchEntityException) {
            return $e->getMessage();
        }

        return (string) __('A database or system error occurred; its details are in the log.');
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Automatic\ResourceModel\ExistingRules;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Import\Row;
use MageOS\Redirect\Model\Import\RuleBuilder;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\Redirect\PathNormaliser;

/**
 * Turns the URLs a product lost into automatic rules (PLAN-I §6.8, "removed URLs").
 *
 * One rule per path and store view: not-found-only, `source = auto`, a category target, the store
 * view's automatic status code, a priority of 10 (a manual rule that is equally specific wins), and an
 * expiry when `automatic/lifetime_days` is set. A path that
 * already has a rule in the store view (any source, or one made for all store views) is left alone.
 * A path holding `*` or `?` is skipped: written to a rule it would become a pattern or a query rule
 * and match URLs that were never the product's.
 *
 * All the rules of one triggering operation are saved inside one ChangeBuffer::collect(), so a mass
 * action ends in one change event. No transaction of its own wraps the work (collect()'s contract).
 *
 * A store view whose configured automatic status code is invalid gets no rules (a throttled warning
 * says so); the others do. A 410 code makes rules that answer "410 Gone": the validator accepts a
 * 410 rule with a category target, and the matcher answers it with no location, whatever the category.
 *
 * A rule that can't be saved is logged and doesn't stop the others, nor the product operation
 * that already committed; the log entry is critical, once an hour, naming the first cause.
 */
class RuleCreator
{
    /**
     * @param RedirectRepositoryInterface $repository
     * @param RuleBuilder $ruleBuilder
     * @param PathNormaliser $pathNormaliser
     * @param ExistingRules $existingRules
     * @param ChangeBuffer $changeBuffer
     * @param Config $config
     * @param DateTime $dateTime
     * @param Throttle $throttle
     */
    public function __construct(
        private readonly RedirectRepositoryInterface $repository,
        private readonly RuleBuilder $ruleBuilder,
        private readonly PathNormaliser $pathNormaliser,
        private readonly ExistingRules $existingRules,
        private readonly ChangeBuffer $changeBuffer,
        private readonly Config $config,
        private readonly DateTime $dateTime,
        private readonly Throttle $throttle
    ) {
    }

    /**
     * Create the rules for removed URLs.
     *
     * @param mixed[][] $entries One per removed URL
     * @phpstan-param list<array{product_id: int, store_id: int, request_path: string, category_id: int}> $entries
     * @return int How many rules were created
     */
    public function create(array $entries): int
    {
        $byStore = $this->groupByStore($entries);
        if ($byStore === []) {
            return 0;
        }

        $created  = 0;
        $failures = [];
        $invalidType = [];
        $this->changeBuffer->collect(function () use ($byStore, &$created, &$failures, &$invalidType): void {
            $key = 0;
            foreach ($byStore as $storeId => $wanted) {
                if ($this->config->getAutomaticRedirectType($storeId) === null) {
                    $invalidType[$storeId] = \count($wanted);
                    continue;
                }
                $covered = array_flip(array_map(
                    'strtolower',
                    $this->existingRules->findCovered(array_column($wanted, 'path'), $storeId)
                ));
                foreach ($wanted as $entry) {
                    if (isset($covered[strtolower($entry['path'])])) {
                        continue;
                    }
                    try {
                        $this->repository->save($this->ruleBuilder->build($this->row($key++, $entry, $storeId)));
                        $created++;
                    } catch (\Throwable $failure) {
                        $failures[] = [
                            'path'     => $entry['path'],
                            'store_id' => $storeId,
                            'error'    => $failure->getMessage(),
                        ];
                    }
                }
            }
        });

        if ($invalidType !== []) {
            $this->throttle->warning(
                'automatic_invalid_type',
                'MageOS_Redirect did not create automatic redirect rules for removed product URLs because the'
                . ' configured automatic redirect type is not a valid status code. The affected store views'
                . ' (store view ID => URLs skipped) are in the context.',
                ['store_views' => $invalidType]
            );
        }
        if ($failures !== []) {
            $this->throttle->critical(
                'automatic_create_failed',
                'MageOS_Redirect could not create automatic redirect rules for removed product URLs;'
                . ' the product change itself was saved. The count and the first failures are in the context.',
                ['count' => \count($failures), 'failures' => \array_slice($failures, 0, 5)]
            );
        }

        return $created;
    }

    /**
     * The entries by store view, with a stored-form path, skipping the unusable ones and repeats.
     *
     * @param mixed[][] $entries
     * @phpstan-param list<array{product_id: int, store_id: int, request_path: string, category_id: int}> $entries
     * @return mixed[][][]
     * @phpstan-return array<int, list<array{path: string, product_id: int, category_id: int}>>
     */
    private function groupByStore(array $entries): array
    {
        $byStore = [];
        $skipped = [];
        foreach ($entries as $entry) {
            if (strpbrk($entry['request_path'], '*?') !== false) {
                $skipped[] = $entry['request_path'];
                continue;
            }
            $path = $this->pathNormaliser->normalise($entry['request_path']);
            if ($path === '') {
                continue;
            }
            $byStore[$entry['store_id']][strtolower($path)] ??= [
                'path'        => $path,
                'product_id'  => $entry['product_id'],
                'category_id' => $entry['category_id'],
            ];
        }
        if ($skipped !== []) {
            $this->throttle->warning(
                'automatic_skipped_path',
                'MageOS_Redirect did not create automatic redirects for product URL paths containing "*" or "?"'
                . ' (they would become wildcard or query rules and match URLs that were never the product\'s).',
                ['count' => \count($skipped), 'paths' => \array_slice($skipped, 0, 5)]
            );
        }

        return array_map('array_values', $byStore);
    }

    /**
     * The rule for one removed URL, as a row for the shared rule builder.
     *
     * @param int $key
     * @param mixed[] $entry
     * @param int $storeId
     * @phpstan-param array{path: string, product_id: int, category_id: int} $entry
     * @return Row
     */
    private function row(int $key, array $entry, int $storeId): Row
    {
        $days    = $this->config->getAutomaticLifetimeDays($storeId);
        $expires = $days === null ? null : gmdate('Y-m-d H:i:s', $this->dateTime->gmtTimestamp() + $days * 86400);

        return new Row(
            $key,
            $entry['path'],
            $entry['path'],
            [$storeId],
            RedirectInterface::SOURCE_AUTO,
            RedirectInterface::TARGET_TYPE_CATEGORY,
            null,
            $entry['category_id'],
            (int) $this->config->getAutomaticRedirectType($storeId),
            true,
            true,
            $expires,
            \sprintf('Created automatically when product %d was removed.', $entry['product_id']),
            RedirectInterface::DEFAULT_AUTOMATIC_SORT_ORDER
        );
    }
}

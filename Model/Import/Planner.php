<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Framework\Phrase;
use Magento\ImportExport\Model\Import as ImportModel;

/**
 * Works out, for a whole file at once, what an import would do — or why it can't.
 *
 * A rule is identified by its request path (as stored), source and exact set of store views. What each
 * behaviour does with a row:
 *
 * - Add/Update (`append`): a row whose identity matches a stored rule updates it; a row that matches
 *   none creates a rule. A row that shares a path, source and store view with a stored rule whose store
 *   views differ is a conflict and refuses the file.
 * - Replace: as Add/Update, and then every stored rule that no row of the file identifies is deleted, but
 *   only among the sources the file contains (a file of manual rules leaves automatic rules alone). A
 *   stored rule that overlaps a row without being identified by it is no conflict: it is deleted and the
 *   row creates its replacement.
 * - Delete: a row deletes the rule it identifies; a row that identifies none refuses the file.
 *
 * Two rows of the file that share a path, source and store view refuse the file, whatever the behaviour.
 * Nothing is written here; the Plan is executed by RuleWriter only when it holds no problem.
 */
class Planner
{
    /**
     * @param StoredRules $storedRules
     * @param StoreViewCodes $storeViewCodes
     */
    public function __construct(
        private readonly StoredRules $storedRules,
        private readonly StoreViewCodes $storeViewCodes
    ) {
    }

    /**
     * Plan the import of rows that were each read without problems.
     *
     * @param string $behavior One of the ImportModel::BEHAVIOR_* codes; anything but replace and delete is add/update
     * @param Row[] $rows
     * @return Plan
     */
    public function plan(string $behavior, array $rows): Plan
    {
        ksort($rows);
        $delete = $behavior === ImportModel::BEHAVIOR_DELETE;
        $replace = $behavior === ImportModel::BEHAVIOR_REPLACE;

        $errors   = [];
        $deletes  = [];
        $updates  = [];
        $creates  = [];
        $deferred = [];
        $seen     = [];

        foreach ($rows as $key => $row) {
            $bucket = mb_strtolower($row->normalisedPath) . "\0" . $row->source;
            $twin   = $this->twin($seen[$bucket] ?? [], $row);
            if ($twin !== null) {
                $errors[$key][] = __(
                    'Row %1 repeats row %2: the same "request_path", "source" and store. A rule can appear'
                    . ' once for each store.',
                    $row->number(),
                    $twin->number()
                );
                continue;
            }
            $seen[$bucket][] = $row;

            $covering = $this->storedRules->covering($row->normalisedPath, $row->source, $row->storeIds);
            $stored   = $covering === [] ? [] : $this->storedRules->storeIds(array_keys($covering));
            $exact    = null;
            $others   = [];
            foreach (array_keys($covering) as $ruleId) {
                $ruleStores = $stored[$ruleId] ?? [];
                if ($exact === null && $ruleStores === $row->storeIds) {
                    $exact = $ruleId;
                } else {
                    $others[$ruleId] = $ruleStores;
                }
            }

            if ($delete) {
                if ($exact !== null) {
                    $deletes[$exact] = $exact;
                    continue;
                }
                $errors[$key][] = $this->nothingToDelete($row, $others);
                continue;
            }

            if ($exact !== null && isset($updates[$exact])) {
                $errors[$key][] = __(
                    'Row %1 repeats row %2: the same "request_path", "source" and store. A rule can appear'
                    . ' once for each store.',
                    $row->number(),
                    $updates[$exact]->number()
                );
                continue;
            }
            if ($exact !== null && $others === []) {
                $updates[$exact] = $row;
            } elseif ($others === []) {
                $creates[$key] = $row;
            } elseif ($replace) {
                $deferred[$key] = [$row, $others];
            } else {
                $errors[$key][] = $this->conflict($row, $others, 'append');
            }
        }

        foreach ($deferred as $key => [$row, $others]) {
            if (array_intersect_key($others, $updates) !== []) {
                $errors[$key][] = $this->conflict($row, $others, 'replace');
                continue;
            }
            $creates[$key] = $row;
        }

        if ($replace) {
            $sources = array_values(array_unique(array_map(static fn (Row $row): string => $row->source, $rows)));
            foreach ($this->storedRules->idsBySource($sources) as $ruleId) {
                if (!isset($updates[$ruleId])) {
                    $deletes[$ruleId] = $ruleId;
                }
            }
        }

        ksort($creates);
        ksort($errors);

        return new Plan($errors, array_values($deletes), $updates, array_values($creates));
    }

    /**
     * The earlier row that shares a store view with this one, if any.
     *
     * @param Row[] $earlier Rows with the same path and source
     * @param Row $row
     * @return Row|null
     */
    private function twin(array $earlier, Row $row): ?Row
    {
        foreach ($earlier as $other) {
            if (array_intersect($other->storeIds, $row->storeIds) !== []) {
                return $other;
            }
        }

        return null;
    }

    /**
     * Why a Delete row found nothing to delete.
     *
     * @param Row $row
     * @param int[][] $others Rules that have the path and source in some of the row's store views
     * @return Phrase
     */
    private function nothingToDelete(Row $row, array $others): Phrase
    {
        $message = __(
            'No rule has "request_path" "%1", "source" "%2" and exactly the stores %3, so there is nothing'
            . ' to delete.',
            $row->requestPath,
            $row->source,
            $this->storeViewCodes->describe($row->storeIds)
        );
        if ($others === []) {
            return $message;
        }

        return __('%1 %2', $message, __(
            'A rule with that path is rule %1, which covers stores %2; list exactly those to delete it.',
            (int) array_key_first($others),
            $this->storeViewCodes->describe((array) reset($others))
        ));
    }

    /**
     * Why a row collides with a stored rule it does not identify.
     *
     * @param Row $row
     * @param int[][] $others Rule ID => its store views
     * @param string $mode append or replace
     * @return Phrase
     */
    private function conflict(Row $row, array $others, string $mode): Phrase
    {
        $described = [];
        foreach ($others as $ruleId => $stores) {
            $described[] = __('rule %1 (stores %2)', $ruleId, $this->storeViewCodes->describe($stores))->render();
        }

        $hint = $mode === 'append'
            ? __('Add/Update only changes a rule whose stores are exactly the row\'s. List the same'
                . ' stores as that rule, delete it first, or use Replace.')
            : __('Another row of the file already identifies that rule, so it is kept.');

        return __(
            'Another rule already uses "request_path" "%1" with "source" "%2" in some of this row\'s stores'
            . ' (%3): %4. %5',
            $row->requestPath,
            $row->source,
            $this->storeViewCodes->describe($row->storeIds),
            implode('; ', $described),
            $hint
        );
    }
}

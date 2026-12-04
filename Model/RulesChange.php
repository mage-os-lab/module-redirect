<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

/**
 * What changed in a set of redirect rules: the payload of the `mageos_redirect_rules_changed` event.
 *
 * One event per change, however it happened — a save or delete, a bulk import or mass action (one
 * event at the end), or an expiry run — so everything that depends on the rules reacts in one
 * place: the rule cache is cleaned, cached pages under an always-apply rule are purged, and Seo's
 * sitemaps are rebuilt.
 *
 * Each entry describes one rule as it was before the change and as it is after; either side is
 * null for a created or deleted rule. A side lists the rule's request path, its store views (0 =
 * all), whether it is a pattern, its literal prefix, whether it applies only on a 404, and whether
 * it is active.
 *
 * @phpstan-type RuleState array{
 *     request_path: string,
 *     store_ids: int[],
 *     is_wildcard: bool,
 *     literal_prefix: string,
 *     not_found_only: bool,
 *     is_active: bool
 * }
 * @phpstan-type RuleChange array{redirect_id: int, before: RuleState|null, after: RuleState|null}
 */
class RulesChange
{
    public const EVENT_NAME = 'mageos_redirect_rules_changed';

    /**
     * The key the change is dispatched under: `$observer->getEvent()->getData('change')`.
     */
    public const EVENT_KEY = 'change';

    /**
     * Where the resource model leaves a saved or deleted rule's RuleChange entry on the model, for
     * the commit observer that turns it into this event (PLAN-I §6.13).
     */
    public const MODEL_DATA_KEY = 'mageos_redirect_rule_change';

    /**
     * @param mixed[] $changes RuleChange entries
     * @phpstan-param list<RuleChange> $changes
     */
    public function __construct(
        private readonly array $changes
    ) {
    }

    /**
     * Every rule's before and after state.
     *
     * @return mixed[]
     * @phpstan-return list<RuleChange>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }

    /**
     * Whether the change alters which live URLs redirect.
     *
     * True when an active always-apply rule appeared, went, or changed its path, store views or
     * stage.
     *
     * @return bool
     */
    public function affectsAlwaysApplyRules(): bool
    {
        foreach ($this->changes as $change) {
            $before = $this->servesAlways($change['before']) ? $change['before'] : null;
            $after  = $this->servesAlways($change['after']) ? $change['after'] : null;
            if ($before === null && $after === null) {
                continue;
            }
            if ($before === null || $after === null
                || $before['request_path'] !== $after['request_path']
                || $this->sortedStores($before) !== $this->sortedStores($after)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The store views any changed rule applied to, before or after; 0 = all store views.
     *
     * @return int[]
     */
    public function getStoreIds(): array
    {
        $perState = [];
        foreach ($this->changes as $change) {
            foreach ([$change['before'], $change['after']] as $state) {
                if ($state !== null) {
                    $perState[] = $state['store_ids'];
                }
            }
        }
        $storeIds = array_values(array_unique(array_map('intval', array_merge([], ...$perState))));
        sort($storeIds);

        return $storeIds;
    }

    /**
     * Whether a rule state is an active always-apply rule.
     *
     * @param mixed[]|null $state
     * @phpstan-param RuleState|null $state
     * @return bool
     */
    private function servesAlways(?array $state): bool
    {
        return $state !== null && $state['is_active'] && !$state['not_found_only'];
    }

    /**
     * A state's store views, sorted, for comparison.
     *
     * @param mixed[] $state
     * @phpstan-param RuleState $state
     * @return int[]
     */
    private function sortedStores(array $state): array
    {
        $storeIds = array_map('intval', $state['store_ids']);
        sort($storeIds);

        return $storeIds;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\TestUrl;

use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\MatchResult;

/**
 * Turns Explain's answer into sentences a merchant can read, for Test a URL and `redirect:test`.
 *
 * It is the one wording of an explanation, so the admin page and the command say the same thing.
 * It returns plain text and ids, never markup: the page escapes every string it prints and links
 * the rule ids, the command prints the text as it is. It decides nothing: every fact comes from the
 * explanation, which is the matcher's own decision step by step.
 *
 * @phpstan-import-type Decision from Matcher
 * @phpstan-import-type Considered from Matcher
 * @phpstan-type ConsideredRule array{
 *     redirect_id: int,
 *     request_path: string,
 *     description: string,
 *     used: bool
 * }
 * @phpstan-type StageReport array{
 *     stage: string,
 *     title: string,
 *     verdict: string,
 *     matched: bool,
 *     redirect_id: int|null,
 *     rule_path: string|null,
 *     status_code: int|null,
 *     location: string|null,
 *     notes: list<string>,
 *     considered: list<ConsideredRule>
 * }
 * @phpstan-type Report array{
 *     lookup: list<string>,
 *     stages: list<StageReport>,
 *     conclusion: string,
 *     matched: bool
 * }
 */
class Narrator
{
    /**
     * Describe an explanation.
     *
     * @param mixed[] $explanation What Model\Explain::explain() returned
     * @param string $storeLabel The store view's name
     * @return mixed[]
     * @phpstan-return Report
     */
    public function narrate(array $explanation, string $storeLabel): array
    {
        $always   = $this->stage($explanation['always'], RedirectMatcherInterface::STAGE_ALWAYS);
        $notFound = $this->stage($explanation['not_found'], RedirectMatcherInterface::STAGE_NOT_FOUND);

        return [
            'lookup'     => $this->lookup($explanation, $storeLabel),
            'stages'     => [$always, $notFound],
            'conclusion' => $this->conclusion($always, $notFound),
            'matched'    => $always['matched'] || $notFound['matched'],
        ];
    }

    /**
     * What was looked up.
     *
     * @param mixed[] $explanation
     * @param string $storeLabel
     * @return string[]
     * @phpstan-return list<string>
     */
    private function lookup(array $explanation, string $storeLabel): array
    {
        $lines = [
            (string) __('Address: %1', $explanation['input']),
            (string) __('Store: %1', $storeLabel),
            $explanation['path'] === ''
                ? (string) __('Path looked up: (the home page)')
                : (string) __('Path looked up: %1', $explanation['path']),
        ];
        if ($explanation['query'] !== '') {
            $lines[] = (string) __('Query string: %1', $explanation['query']);
        }
        if ($explanation['outside_store']) {
            $lines[] = (string) __(
                'This address is not under the store\'s own web address, so only its path was used.'
            );
        }

        return $lines;
    }

    /**
     * Describe one stage's decision.
     *
     * @param mixed[] $decision
     * @param string $stage
     * @phpstan-param Decision $decision
     * @return mixed[]
     * @phpstan-return StageReport
     */
    private function stage(array $decision, string $stage): array
    {
        $result  = $decision['status'] === Matcher::STATUS_MATCHED ? $decision['result'] : null;
        $always  = $stage === RedirectMatcherInterface::STAGE_ALWAYS;
        $matched = $result instanceof MatchResultInterface;
        $ruleId  = $result?->getRedirectId();

        $considered = [];
        $rulePath   = null;
        foreach ($decision['considered'] as $rule) {
            $used = $rule['outcome'] === Matcher::OUTCOME_MATCHED;
            if ($used && $ruleId !== null && $rule['redirect_id'] === $ruleId) {
                $rulePath = $rule['request_path'];
            }
            $considered[] = [
                'redirect_id'  => $rule['redirect_id'],
                'request_path' => $rule['request_path'],
                'description'  => $this->describeRule($rule, $ruleId),
                'used'         => $used,
            ];
        }

        return [
            'stage'       => $stage,
            'title'       => $always
                ? (string) __('Always-apply rules (checked before Magento looks for a page)')
                : (string) __('Not-found-only rules (checked only when Magento has no page at this address)'),
            'verdict'     => $this->verdict($decision, $always),
            'matched'     => $matched,
            'redirect_id' => $ruleId,
            'rule_path'   => $rulePath,
            'status_code' => $result?->getStatusCode(),
            'location'    => $result?->getLocation(),
            'notes'       => $this->notes($decision),
            'considered'  => $considered,
        ];
    }

    /**
     * The one-sentence answer of a stage.
     *
     * @param mixed[] $decision
     * @param bool $always
     * @phpstan-param Decision $decision
     * @return string
     */
    private function verdict(array $decision, bool $always): string
    {
        if ($decision['status'] === Matcher::STATUS_DISABLED) {
            return (string) __(
                'Redirects are switched off for this store, so no rule is checked'
                . ' (Stores → Configuration → MageOS SEO → Redirects → Enable Redirects).'
            );
        }

        if ($decision['status'] === Matcher::STATUS_TOO_LONG) {
            return (string) __(
                'This address is too long. Please keep the address under %1 bytes.',
                Matcher::MAX_REQUEST_LENGTH
            );
        }

        $result = $decision['result'];
        if ($decision['status'] === Matcher::STATUS_MATCHED && $result instanceof MatchResultInterface) {
            $who = $result->getRedirectId() === null
                ? (string) __('An automatic redirect for an unavailable product')
                : (string) __('A rule');
            if ($result->getLocation() === null) {
                return (string) __(
                    '%1 applies: it answers "410 Gone" and shows the not-found page.',
                    $who
                );
            }
            if ($result->getStatusCode() === MatchResult::SEE_OTHER) {
                return (string) __(
                    '%1 applies: its status code was written into the database as 303, so it redirects to the'
                    . ' store\'s home page (%2) with status 303, whatever its target.',
                    $who,
                    $result->getLocation()
                );
            }

            return (string) __(
                '%1 applies: it redirects to %2 with status %3.',
                $who,
                $result->getLocation(),
                $result->getStatusCode()
            );
        }

        if (!$decision['has_rules']) {
            return $always
                ? (string) __('This store has no active always-apply rules, so nothing is checked.')
                : (string) __('This store has no active not-found-only rules.');
        }

        return (string) __('None of the active rules matches this address.');
    }

    /**
     * Extra remarks on a stage.
     *
     * @param mixed[] $decision
     * @phpstan-param Decision $decision
     * @return string[]
     * @phpstan-return list<string>
     */
    private function notes(array $decision): array
    {
        $notes = [];
        if ($decision['status'] !== Matcher::STATUS_DISABLED && $decision['case_sensitive']) {
            $notes[] = (string) __('This store matches letter case exactly.');
        }
        if ($decision['automatic_asked'] && $decision['status'] === Matcher::STATUS_NO_MATCH) {
            $notes[] = (string) __(
                'Automatic redirects for unavailable products were checked too (when switched on) and'
                . ' do not apply.'
            );
        }

        return $notes;
    }

    /**
     * What happened to one rule that was looked at.
     *
     * @param mixed[] $rule
     * @param int|null $answeredBy The ID of the rule the stage's result carries (the fallback carries its own)
     * @phpstan-param Considered $rule
     * @return string
     */
    private function describeRule(array $rule, ?int $answeredBy): string
    {
        $kind = $rule['kind'] === Matcher::KIND_WILDCARD
            ? (string) __('wildcard rule')
            : (string) __('exact rule');
        if ($rule['captures'] !== []) {
            $kind .= ' ' . (string) __('(the * matched: %1)', implode(', ', $rule['captures']));
        }

        $outcome = match ($rule['outcome']) {
            Matcher::OUTCOME_MATCHED => (string) __('This rule applies.'),
            Matcher::OUTCOME_CASE_MISMATCH => (string) __(
                'Skipped: this store matches letter case exactly and the rule\'s path differs in case.'
            ),
            Matcher::OUTCOME_ENTITY_UNAVAILABLE => $answeredBy !== null && $rule['redirect_id'] === $answeredBy
                ? (string) __(
                    'Its category is unavailable in this store, so the automatic redirect\'s fallback answers.'
                )
                : (string) __(
                    'Skipped: the product, category or CMS page it points to is disabled or missing in this store.'
                ),
            Matcher::OUTCOME_ROOT_CATEGORY => $answeredBy !== null && $rule['redirect_id'] === $answeredBy
                ? (string) __(
                    'Its category is the installation root, which has no page, so the automatic redirect\'s'
                    . ' fallback answers.'
                )
                : (string) __(
                    'Skipped: its category is the installation root (ID 0), which has no page, and applies only'
                    . ' in stores whose root category is 0.'
                ),
            Matcher::OUTCOME_TARGET_INVALID => (string) __(
                'Skipped: its target or status code is unusable, or it would redirect the URL to itself.'
            ),
            Matcher::OUTCOME_UNSAFE_TARGET => (string) __('Skipped: its target was refused as unsafe.'),
            default => (string) __('Skipped (%1).', $rule['outcome']),
        };
        if ($rule['detail'] !== '' && $rule['outcome'] !== Matcher::OUTCOME_MATCHED) {
            $outcome .= ' ' . $rule['detail'];
        }

        // The priority decides between rules that are equally specific, so each line names it.
        return ucfirst($kind) . ', ' . (string) __('priority %1', $rule['sort_order']) . '. ' . $outcome;
    }

    /**
     * What a visitor gets, from both stages together.
     *
     * @param mixed[] $always
     * @param mixed[] $notFound
     * @phpstan-param StageReport $always
     * @phpstan-param StageReport $notFound
     * @return string
     */
    private function conclusion(array $always, array $notFound): string
    {
        if ($always['matched']) {
            return $always['location'] === null
                ? (string) __(
                    'Result: visitors get the not-found page with status 410, whatever Magento has at this'
                    . ' address.'
                )
                : (string) __(
                    'Result: visitors are redirected to %1 with status %2, whatever Magento has at this address.',
                    $always['location'],
                    $always['status_code']
                );
        }
        if ($notFound['matched']) {
            return $notFound['location'] === null
                ? (string) __(
                    'Result: if Magento has a page at this address it is shown; if not, visitors get the'
                    . ' not-found page with status 410.'
                )
                : (string) __(
                    'Result: if Magento has a page at this address it is shown; if not, visitors are'
                    . ' redirected to %1 with status %2.',
                    $notFound['location'],
                    $notFound['status_code']
                );
        }

        return (string) __('Result: no rule applies. Magento answers as it would without this module.');
    }
}

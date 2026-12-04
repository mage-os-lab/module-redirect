<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Ui\TestUrl;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\MatchResult;
use MageOS\Redirect\Ui\TestUrl\Narrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The words of Test a URL and `redirect:test`: only what the explanation says, said for a merchant.
 */
class NarratorTest extends TestCase
{
    public function testAnAlwaysApplyRuleIsReportedWithItsLocationAndStatus(): void
    {
        $report = $this->narrate(
            $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 301, 'https://shop.test/new', 'old/*'),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );

        $always = $report['stages'][0];
        $this->assertTrue($report['matched']);
        $this->assertTrue($always['matched']);
        $this->assertSame(5, $always['redirect_id']);
        $this->assertSame('old/*', $always['rule_path']);
        $this->assertSame(301, $always['status_code']);
        $this->assertSame('https://shop.test/new', $always['location']);
        $this->assertStringContainsString('redirects to https://shop.test/new with status 301', $always['verdict']);
        $this->assertStringContainsString(
            'redirected to https://shop.test/new with status 301, whatever Magento has',
            $report['conclusion']
        );
        $this->assertFalse($report['stages'][1]['matched']);
    }

    public function testANotFoundOnlyRuleIsReportedAsApplyingOnlyWithoutAPage(): void
    {
        $report = $this->narrate(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true),
            $this->matched(RedirectMatcherInterface::STAGE_NOT_FOUND, 8, 302, 'https://shop.test/sale', 'gone')
        );

        $this->assertTrue($report['matched']);
        $this->assertStringContainsString('if Magento has a page at this address it is shown', $report['conclusion']);
        $this->assertStringContainsString('https://shop.test/sale with status 302', $report['conclusion']);
        $this->assertSame(8, $report['stages'][1]['redirect_id']);
    }

    public function testA410RuleHasNoLocation(): void
    {
        $result   = new MatchResult(3, RedirectMatcherInterface::STAGE_ALWAYS, 410, null, false);
        $decision = $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 3, 410, null, 'removed', $result);

        $report = $this->narrate($decision, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));

        $this->assertNull($report['stages'][0]['location']);
        $this->assertStringContainsString('410 Gone', $report['stages'][0]['verdict']);
        $this->assertStringContainsString('status 410', $report['conclusion']);
    }

    public function testAnAutomaticRedirectHasNoRuleToLinkTo(): void
    {
        $result = new MatchResult(
            null,
            RedirectMatcherInterface::STAGE_NOT_FOUND,
            301,
            'https://shop.test/shoes',
            true
        );
        $stage  = $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND);
        $stage['status'] = Matcher::STATUS_MATCHED;
        $stage['result'] = $result;

        $report = $this->narrate($this->nothing(RedirectMatcherInterface::STAGE_ALWAYS), $stage);

        $this->assertNull($report['stages'][1]['redirect_id']);
        $this->assertStringContainsString('automatic redirect', $report['stages'][1]['verdict']);
        $this->assertTrue($report['matched']);
    }

    public function testNothingMatchingSaysSoAndNamesNoRule(): void
    {
        $report = $this->narrate(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );

        $this->assertFalse($report['matched']);
        $this->assertStringContainsString('None of the active rules', $report['stages'][0]['verdict']);
        $this->assertStringContainsString('no active not-found-only rules', $report['stages'][1]['verdict']);
        $this->assertStringContainsString('no rule applies', $report['conclusion']);
    }

    public function testASwitchedOffStoreSaysWhereToSwitchItOn(): void
    {
        $off = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS);
        $off['status'] = Matcher::STATUS_DISABLED;

        $report = $this->narrate($off, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));

        $this->assertStringContainsString('switched off', $report['stages'][0]['verdict']);
        $this->assertStringContainsString('Enable Redirects', $report['stages'][0]['verdict']);
    }

    public function testARequestOverTheLengthCapSaysSoAndNamesTheCap(): void
    {
        $long = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS);
        $long['status'] = Matcher::STATUS_TOO_LONG;

        $report = $this->narrate($long, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));

        $this->assertSame(
            'This address is too long. Please keep the address under 8192 bytes.',
            $report['stages'][0]['verdict']
        );
    }

    /**
     * @dataProvider outcomes
     * @param string $outcome
     * @param string $expected
     */
    #[DataProvider('outcomes')]
    public function testEachSkippedRuleSaysWhy(string $outcome, string $expected): void
    {
        $stage = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $stage['considered'] = [[
            'redirect_id'  => 4,
            'request_path' => 'shoes/*',
            'kind'         => Matcher::KIND_WILDCARD,
            'store_id'     => 1,
            'sort_order'   => 5,
            'captures'     => ['red', 'boots'],
            'outcome'      => $outcome,
            'detail'       => 'extra detail',
        ]];

        $rule = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND))['stages'][0]
            ['considered'][0];

        $this->assertStringContainsString($expected, $rule['description']);
        $this->assertStringContainsString(
            'Wildcard rule (the * matched: red, boots), priority 5.',
            $rule['description']
        );
        $this->assertSame(4, $rule['redirect_id']);
        $this->assertSame('shoes/*', $rule['request_path']);
        $this->assertSame($outcome === Matcher::OUTCOME_MATCHED, $rule['used']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function outcomes(): array
    {
        return [
            'matched'          => [Matcher::OUTCOME_MATCHED, 'This rule applies.'],
            'case'             => [Matcher::OUTCOME_CASE_MISMATCH, 'differs in case'],
            'entity'           => [Matcher::OUTCOME_ENTITY_UNAVAILABLE, 'disabled or missing in this store'],
            'invalid'          => [Matcher::OUTCOME_TARGET_INVALID, 'unusable'],
            'unsafe'           => [Matcher::OUTCOME_UNSAFE_TARGET, 'refused as unsafe'],
            'unknown outcome'  => ['something_new', 'Skipped (something_new).'],
        ];
    }

    public function testTheDetailOfASkippedRuleIsKeptButNotThatOfTheRuleUsed(): void
    {
        $stage = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $row   = [
            'redirect_id' => 4, 'request_path' => 'a', 'kind' => Matcher::KIND_EXACT, 'store_id' => 0,
            'sort_order' => 0,
            'captures' => [], 'outcome' => Matcher::OUTCOME_TARGET_INVALID, 'detail' => 'DETAIL-A',
        ];
        $stage['considered'] = [$row, ['outcome' => Matcher::OUTCOME_MATCHED, 'detail' => 'DETAIL-B'] + $row];

        $considered = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND))
            ['stages'][0]['considered'];

        $this->assertStringContainsString('DETAIL-A', $considered[0]['description']);
        $this->assertStringNotContainsString('DETAIL-B', $considered[1]['description']);
        $this->assertStringStartsWith('Exact rule, priority 0.', $considered[0]['description']);
    }

    public function testTheLookupNamesTheStoreThePathAndTheQuery(): void
    {
        $explanation = $this->explanation(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
        $explanation['query']         = 'a=1';
        $explanation['outside_store'] = true;

        $lookup = (new Narrator())->narrate($explanation, 'French')['lookup'];

        $this->assertSame('Address: /old', $lookup[0]);
        $this->assertSame('Store: French', $lookup[1]);
        $this->assertSame('Path looked up: old', $lookup[2]);
        $this->assertSame('Query string: a=1', $lookup[3]);
        $this->assertStringContainsString('not under the store', $lookup[4]);
    }

    public function testTheHomePageHasNoPathToShow(): void
    {
        $explanation         = $this->explanation(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
        $explanation['path'] = '';

        $this->assertSame(
            'Path looked up: (the home page)',
            (new Narrator())->narrate($explanation, 'Default')['lookup'][2]
        );
    }

    public function testTheAutomaticCheckIsMentionedWhenItWasAsked(): void
    {
        $stage = $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND, true);
        $stage['automatic_asked'] = true;

        $notes = $this->narrate($this->nothing(RedirectMatcherInterface::STAGE_ALWAYS), $stage)['stages'][1]['notes'];

        $this->assertCount(1, $notes);
        $this->assertStringContainsString('Automatic redirects', $notes[0]);
    }

    public function testTheStageTitlesAndTheNothingToCheckVerdictsAreWordedExactly(): void
    {
        $report = $this->narrate(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );

        $always   = $report['stages'][0];
        $notFound = $report['stages'][1];
        $this->assertSame(RedirectMatcherInterface::STAGE_ALWAYS, $always['stage']);
        $this->assertSame(RedirectMatcherInterface::STAGE_NOT_FOUND, $notFound['stage']);
        $this->assertSame('Always-apply rules (checked before Magento looks for a page)', $always['title']);
        $this->assertSame(
            'Not-found-only rules (checked only when Magento has no page at this address)',
            $notFound['title']
        );
        $this->assertSame('This store has no active always-apply rules, so nothing is checked.', $always['verdict']);
        $this->assertSame('This store has no active not-found-only rules.', $notFound['verdict']);
        $this->assertSame(
            'Result: no rule applies. Magento answers as it would without this module.',
            $report['conclusion']
        );
        $this->assertFalse($report['matched']);
        $this->assertSame([], $always['considered']);
        $this->assertNull($always['redirect_id']);
        $this->assertNull($always['rule_path']);
        $this->assertNull($always['status_code']);
        $this->assertNull($always['location']);
    }

    public function testTheSwitchedOffVerdictIsWordedExactly(): void
    {
        $off           = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $off['status'] = Matcher::STATUS_DISABLED;

        $report = $this->narrate($off, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));

        $this->assertSame(
            'Redirects are switched off for this store, so no rule is checked'
            . ' (Stores → Configuration → MageOS SEO → Redirects → Enable Redirects).',
            $report['stages'][0]['verdict']
        );
    }

    public function testEveryMatchedVerdictAndConclusionIsWordedExactly(): void
    {
        $always = $this->narrate(
            $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 301, 'https://s/new', 'old'),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
        $this->assertSame(
            'A rule applies: it redirects to https://s/new with status 301.',
            $always['stages'][0]['verdict']
        );
        $this->assertSame(
            'Result: visitors are redirected to https://s/new with status 301, whatever Magento has at this address.',
            $always['conclusion']
        );

        $gone = new MatchResult(3, RedirectMatcherInterface::STAGE_ALWAYS, 410, null, false);
        $always = $this->narrate(
            $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 3, 410, null, 'removed', $gone),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );
        $this->assertSame(
            'A rule applies: it answers "410 Gone" and shows the not-found page.',
            $always['stages'][0]['verdict']
        );
        $this->assertSame(
            'Result: visitors get the not-found page with status 410, whatever Magento has at this address.',
            $always['conclusion']
        );

        $notFound = $this->narrate(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true),
            $this->matched(RedirectMatcherInterface::STAGE_NOT_FOUND, 8, 302, 'https://s/sale', 'gone')
        );
        $this->assertSame(
            'Result: if Magento has a page at this address it is shown; if not, visitors are redirected to'
            . ' https://s/sale with status 302.',
            $notFound['conclusion']
        );
        $this->assertSame('gone', $notFound['stages'][1]['rule_path']);
        $this->assertSame(302, $notFound['stages'][1]['status_code']);
        $this->assertSame('https://s/sale', $notFound['stages'][1]['location']);

        $gone     = new MatchResult(9, RedirectMatcherInterface::STAGE_NOT_FOUND, 410, null, false);
        $notFound = $this->narrate(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true),
            $this->matched(RedirectMatcherInterface::STAGE_NOT_FOUND, 9, 410, null, 'x', $gone)
        );
        $this->assertSame(
            'Result: if Magento has a page at this address it is shown; if not, visitors get the not-found page'
            . ' with status 410.',
            $notFound['conclusion']
        );
    }

    public function testAnAutomaticRedirectIsNamedAsSuchAndAnAutomaticGoneToo(): void
    {
        $result = new MatchResult(null, RedirectMatcherInterface::STAGE_NOT_FOUND, 301, 'https://s/shoes', true);
        $stage  = $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND);
        $stage['status'] = Matcher::STATUS_MATCHED;
        $stage['result'] = $result;

        $report = $this->narrate($this->nothing(RedirectMatcherInterface::STAGE_ALWAYS), $stage)['stages'][1];

        $this->assertSame(
            'An automatic redirect for an unavailable product applies: it redirects to https://s/shoes'
            . ' with status 301.',
            $report['verdict']
        );
        $this->assertNull($report['rule_path']);
    }

    public function testTheRulePathIsOnlyTakenFromTheRuleThatWasUsed(): void
    {
        $stage = $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 301, 'https://s/new', 'right');
        $other = [
            'redirect_id' => 6, 'request_path' => 'wrong-id', 'kind' => Matcher::KIND_EXACT, 'store_id' => 0,
            'sort_order' => 0, 'captures' => [], 'outcome' => Matcher::OUTCOME_MATCHED, 'detail' => '',
        ];
        $unused = ['redirect_id' => 5, 'request_path' => 'not-used', 'outcome' => Matcher::OUTCOME_TARGET_INVALID]
            + $other;
        $stage['considered'] = [$other, $unused, $stage['considered'][0]];

        $report = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND))['stages'][0];

        $this->assertSame('right', $report['rule_path']);
        $this->assertSame([true, false, true], array_column($report['considered'], 'used'));
    }

    public function testARuleThatWasNotUsedNeverSuppliesTheRulePathEvenWhenItsIdIsTheOnesUsed(): void
    {
        $stage = $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 301, 'https://s/new', 'right');
        $stage['considered'][] = [
            'redirect_id' => 5, 'request_path' => 'not-used', 'kind' => Matcher::KIND_EXACT, 'store_id' => 0,
            'sort_order' => 0, 'captures' => [], 'outcome' => Matcher::OUTCOME_TARGET_INVALID, 'detail' => '',
        ];

        $report = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND))['stages'][0];

        $this->assertSame('right', $report['rule_path']);
    }

    public function testAnAutomaticRuleAnsweredByItsFallbackIsNotWordedAsSkipped(): void
    {
        $stage = $this->matched(RedirectMatcherInterface::STAGE_NOT_FOUND, 8, 301, 'https://s/', 'cat');
        $stage['considered'][0]['outcome'] = Matcher::OUTCOME_ENTITY_UNAVAILABLE;
        $other = [
            'redirect_id' => 9, 'request_path' => 'other', 'kind' => Matcher::KIND_EXACT, 'store_id' => 0,
            'sort_order' => 0, 'captures' => [], 'outcome' => Matcher::OUTCOME_ENTITY_UNAVAILABLE, 'detail' => '',
        ];
        $stage['considered'][] = $other;

        $report = $this->narrate($this->nothing(RedirectMatcherInterface::STAGE_ALWAYS), $stage)['stages'][1];

        $this->assertSame(
            'Exact rule, priority 0. Its category is unavailable in this store, so the automatic redirect\'s'
            . ' fallback answers.',
            $report['considered'][0]['description']
        );
        $this->assertSame(
            'Exact rule, priority 0. Skipped: the product, category or CMS page it points to is disabled or'
            . ' missing in this store.',
            $report['considered'][1]['description'],
            'A rule the result does not carry is still worded as skipped.'
        );
    }

    public function testAHandWritten303IsWordedAsSendingToTheHomePage(): void
    {
        $stage = $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 303, 'https://s/', 'old');

        $report = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));

        $this->assertSame(
            'A rule applies: its status code was written into the database as 303, so it redirects to the'
            . ' store\'s home page (https://s/) with status 303, whatever its target.',
            $report['stages'][0]['verdict']
        );
        $this->assertSame(
            'Result: visitors are redirected to https://s/ with status 303, whatever Magento has at this address.',
            $report['conclusion']
        );
    }

    public function testAnAutomaticRuleAnsweredByItsFallbackBecauseItsCategoryIsTheRootIsWordedAsSuch(): void
    {
        $stage = $this->matched(RedirectMatcherInterface::STAGE_NOT_FOUND, 8, 301, 'https://s/', 'cat');
        $stage['considered'][0]['outcome'] = Matcher::OUTCOME_ROOT_CATEGORY;

        $report = $this->narrate($this->nothing(RedirectMatcherInterface::STAGE_ALWAYS), $stage)['stages'][1];

        $this->assertSame(
            'Exact rule, priority 0. Its category is the installation root, which has no page, so the automatic'
            . ' redirect\'s fallback answers.',
            $report['considered'][0]['description']
        );
    }

    public function testAWildcardRuleWithoutCapturesIsStillNamedAsAWildcardRule(): void
    {
        $stage = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $stage['considered'] = [[
            'redirect_id' => 4, 'request_path' => 'a*', 'kind' => Matcher::KIND_WILDCARD, 'store_id' => 0,
            'sort_order' => 12,
            'captures' => [], 'outcome' => Matcher::OUTCOME_MATCHED, 'detail' => '',
        ]];

        $report = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND))['stages'][0];

        $this->assertSame('Wildcard rule, priority 12. This rule applies.', $report['considered'][0]['description']);
    }

    public function testAMatchStatusWithoutAResultAndAResultWithoutAMatchStatusAreNeitherReportedAsApplying(): void
    {
        $noResult           = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $noResult['status'] = Matcher::STATUS_MATCHED;

        $staleResult           = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $staleResult['result'] = new MatchResult(
            5,
            RedirectMatcherInterface::STAGE_ALWAYS,
            301,
            'https://s/x',
            false
        );

        $notFound = $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND);
        foreach ([$noResult, $staleResult] as $decision) {
            $stage = $this->narrate($decision, $notFound)['stages'][0];

            $this->assertSame('None of the active rules matches this address.', $stage['verdict']);
            $this->assertFalse($stage['matched']);
        }
    }

    public function testTheNotesAreWordedExactlyAndOnlyWhenTheyApply(): void
    {
        $stage                   = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $stage['case_sensitive'] = true;
        $stage['automatic_asked'] = true;

        $notFound = $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND);
        $notes    = $this->narrate($stage, $notFound)['stages'][0]['notes'];

        $this->assertSame(
            [
                'This store matches letter case exactly.',
                'Automatic redirects for unavailable products were checked too (when switched on) and do not apply.',
            ],
            $notes
        );

        $off           = $stage;
        $off['status'] = Matcher::STATUS_DISABLED;
        $this->assertSame([], $this->narrate($off, $notFound)['stages'][0]['notes']);

        $matched = $this->matched(RedirectMatcherInterface::STAGE_ALWAYS, 5, 301, 'https://s/x', 'a');
        $matched['automatic_asked'] = true;
        $this->assertSame([], $this->narrate($matched, $notFound)['stages'][0]['notes']);
    }

    public function testEveryRuleDescriptionIsWordedExactly(): void
    {
        $base = [
            'redirect_id' => 4, 'request_path' => 'a', 'kind' => Matcher::KIND_EXACT, 'store_id' => 0,
            'sort_order' => 0,
            'captures' => [], 'outcome' => Matcher::OUTCOME_MATCHED, 'detail' => 'ignored',
        ];
        $stage = $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS, true);
        $stage['considered'] = [
            $base,
            ['kind' => Matcher::KIND_WILDCARD, 'captures' => ['x'], 'outcome' => Matcher::OUTCOME_CASE_MISMATCH,
                'detail' => 'D1'] + $base,
            ['outcome' => Matcher::OUTCOME_ENTITY_UNAVAILABLE, 'detail' => ''] + $base,
            ['outcome' => Matcher::OUTCOME_TARGET_INVALID, 'detail' => 'D3'] + $base,
            ['outcome' => Matcher::OUTCOME_UNSAFE_TARGET, 'detail' => ''] + $base,
            ['outcome' => 'odd', 'detail' => 'D5'] + $base,
            ['outcome' => Matcher::OUTCOME_ROOT_CATEGORY, 'detail' => 'D6', 'sort_order' => 3] + $base,
        ];

        $report       = $this->narrate($stage, $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND));
        $descriptions = array_column($report['stages'][0]['considered'], 'description');

        $this->assertSame(
            [
                'Exact rule, priority 0. This rule applies.',
                'Wildcard rule (the * matched: x), priority 0. Skipped: this store matches letter case exactly and'
                . ' the rule\'s path differs in case. D1',
                'Exact rule, priority 0. Skipped: the product, category or CMS page it points to is disabled or'
                . ' missing in this store.',
                'Exact rule, priority 0. Skipped: its target or status code is unusable, or it would redirect the URL'
                    . ' to itself. D3',
                'Exact rule, priority 0. Skipped: its target was refused as unsafe.',
                'Exact rule, priority 0. Skipped (odd). D5',
                'Exact rule, priority 3. Skipped: its category is the installation root (ID 0), which has no page,'
                . ' and applies only in stores whose root category is 0. D6',
            ],
            $descriptions
        );
    }

    public function testTheLookupOfAnInsideStoreAddressHasThreeLines(): void
    {
        $explanation = $this->explanation(
            $this->nothing(RedirectMatcherInterface::STAGE_ALWAYS),
            $this->nothing(RedirectMatcherInterface::STAGE_NOT_FOUND)
        );

        $this->assertSame(
            ['Address: /old', 'Store: Default', 'Path looked up: old'],
            (new Narrator())->narrate($explanation, 'Default')['lookup']
        );

        $explanation['outside_store'] = true;
        $this->assertSame(
            'This address is not under the store\'s own web address, so only its path was used.',
            (new Narrator())->narrate($explanation, 'Default')['lookup'][3]
        );
    }

    /**
     * @param array<string, mixed> $always
     * @param array<string, mixed> $notFound
     * @return array<string, mixed>
     */
    private function narrate(array $always, array $notFound): array
    {
        return (new Narrator())->narrate($this->explanation($always, $notFound), 'Default Store View');
    }

    /**
     * @param array<string, mixed> $always
     * @param array<string, mixed> $notFound
     * @return array<string, mixed>
     */
    private function explanation(array $always, array $notFound): array
    {
        return [
            'input'         => '/old',
            'store_id'      => 1,
            'path'          => 'old',
            'query'         => '',
            'outside_store' => false,
            'always'        => $always,
            'not_found'     => $notFound,
        ];
    }

    /**
     * A decision that matched nothing.
     *
     * @param string $stage
     * @param bool $hasRules
     * @return array<string, mixed>
     */
    private function nothing(string $stage, bool $hasRules = false): array
    {
        return [
            'stage'           => $stage,
            'store_id'        => 1,
            'path'            => 'old',
            'query'           => '',
            'status'          => Matcher::STATUS_NO_MATCH,
            'has_rules'       => $hasRules,
            'case_sensitive'  => false,
            'candidates'      => ['old'],
            'considered'      => [],
            'automatic_asked' => false,
            'result'          => null,
        ];
    }

    /**
     * A decision that matched a rule.
     *
     * @param string $stage
     * @param int $ruleId
     * @param int $status
     * @param string|null $location
     * @param string $rulePath
     * @param MatchResult|null $result
     * @return array<string, mixed>
     */
    private function matched(
        string $stage,
        int $ruleId,
        int $status,
        ?string $location,
        string $rulePath,
        ?MatchResult $result = null
    ): array {
        $decision                = $this->nothing($stage, true);
        $decision['status']      = Matcher::STATUS_MATCHED;
        $decision['result']      = $result ?? new MatchResult($ruleId, $stage, $status, $location, false);
        $decision['considered']  = [[
            'redirect_id'  => $ruleId,
            'request_path' => $rulePath,
            'kind'         => Matcher::KIND_EXACT,
            'store_id'     => 0,
            'sort_order'   => 0,
            'captures'     => [],
            'outcome'      => Matcher::OUTCOME_MATCHED,
            'detail'       => '',
        ]];

        return $decision;
    }
}

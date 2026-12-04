<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use MageOS\Redirect\Model\RulesChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seo's sitemaps are rebuilt only when affectsAlwaysApplyRules() says so: a false "yes" rewrites
 * every sitemap file, a false "no" leaves redirected URLs listed.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class RulesChangeTest extends TestCase
{
    /**
     * @dataProvider alwaysApplyCases
     * @param mixed[]|null $before
     * @param mixed[]|null $after
     * @param bool $expected
     * @phpstan-param RuleState|null $before
     * @phpstan-param RuleState|null $after
     */
    #[DataProvider('alwaysApplyCases')]
    public function testAffectsAlwaysApplyRules(?array $before, ?array $after, bool $expected): void
    {
        $change = new RulesChange([['redirect_id' => 1, 'before' => $before, 'after' => $after]]);

        $this->assertSame($expected, $change->affectsAlwaysApplyRules());
    }

    /**
     * @return mixed[]
     * @phpstan-return array<string, array{0: RuleState|null, 1: RuleState|null, 2: bool}>
     */
    public static function alwaysApplyCases(): array
    {
        $always   = self::state();
        $notFound = self::state(['not_found_only' => true]);
        $inactive = self::state(['is_active' => false]);

        return [
            'always-apply rule created'                => [null, $always, true],
            'always-apply rule deleted'                => [$always, null, true],
            'not-found-only rule created'              => [null, $notFound, false],
            'inactive rule created'                    => [null, $inactive, false],
            'always-apply rule deactivated'            => [$always, $inactive, true],
            'rule activated'                           => [$inactive, $always, true],
            'switched to not-found-only'               => [$always, $notFound, true],
            'switched to always-apply'                 => [$notFound, $always, true],
            'path changed'                             => [$always, self::state(['request_path' => 'b']), true],
            'store views changed'                      => [$always, self::state(['store_ids' => [1, 2]]), true],
            'store views reordered only'               => [
                self::state(['store_ids' => [2, 1]]),
                self::state(['store_ids' => [1, 2]]),
                false,
            ],
            'nothing that changes which URLs redirect' => [$always, self::state(), false],
            'not-found-only rule changed'              => [
                $notFound,
                self::state(['not_found_only' => true, 'request_path' => 'b']),
                false,
            ],
        ];
    }

    public function testAnyAffectingEntryMakesTheWholeChangeAffecting(): void
    {
        $change = new RulesChange([
            ['redirect_id' => 1, 'before' => null, 'after' => self::state(['not_found_only' => true])],
            ['redirect_id' => 2, 'before' => null, 'after' => self::state()],
        ]);

        $this->assertTrue($change->affectsAlwaysApplyRules());
    }

    public function testStoreIdsCollectsBothSidesOnceAndSorted(): void
    {
        $change = new RulesChange([
            [
                'redirect_id' => 1,
                'before'      => self::state(['store_ids' => [3, 1]]),
                'after'       => self::state(['store_ids' => [2]]),
            ],
            ['redirect_id' => 2, 'before' => null, 'after' => self::state(['store_ids' => [1, 0]])],
        ]);

        $this->assertSame([0, 1, 2, 3], $change->getStoreIds());
    }

    public function testGetChangesReturnsWhatWasGiven(): void
    {
        $changes = [['redirect_id' => 7, 'before' => null, 'after' => self::state()]];

        $this->assertSame($changes, (new RulesChange($changes))->getChanges());
    }

    /**
     * An active always-apply exact rule for "a" in store view 1, with overrides.
     *
     * @param mixed[] $overrides
     * @return mixed[]
     * @phpstan-return RuleState
     */
    private static function state(array $overrides = []): array
    {
        return [
            'request_path'   => (string) ($overrides['request_path'] ?? 'a'),
            'store_ids'      => array_map('intval', (array) ($overrides['store_ids'] ?? [1])),
            'is_wildcard'    => (bool) ($overrides['is_wildcard'] ?? false),
            'literal_prefix' => (string) ($overrides['literal_prefix'] ?? 'a'),
            'not_found_only' => (bool) ($overrides['not_found_only'] ?? false),
            'is_active'      => (bool) ($overrides['is_active'] ?? true),
        ];
    }
}

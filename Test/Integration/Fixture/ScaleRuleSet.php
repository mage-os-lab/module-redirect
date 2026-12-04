<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * The AC-18 rule set: exact rules (some not-found-only) and wildcard rules spread over first segments.
 *
 * Full size is PLAN-I §7 AC-18's: 13,700 rules — 10,000 exact, of which 230 not-found-only, and 3,700
 * wildcards across 40 first segments. The reduced set keeps the same shape at about 1/50, so the
 * query-count assertions run in every suite run; the full set is the Phase 5 scale run.
 *
 * Paths, under a prefix:
 * - always-apply exact: `<prefix>x/<n>` → `<prefix>new/x/<n>`;
 * - not-found-only exact: `<prefix>gone/<n>` → `<prefix>new/gone/<n>`;
 * - wildcards: `<prefix>s<segment>/w<n>/*` → `<prefix>new/s<segment>/w<n>/$1`, so each segment
 *   `<prefix>s<segment>` is a first literal segment of its own.
 */
class ScaleRuleSet
{
    /**
     * @param int $exact Exact rules in all
     * @param int $notFoundOnly How many of the exact rules are not-found-only
     * @param int $wildcards Wildcard rules (always-apply)
     * @param int $segments First segments the wildcards are spread over
     */
    public function __construct(
        public readonly int $exact,
        public readonly int $notFoundOnly,
        public readonly int $wildcards,
        public readonly int $segments
    ) {
    }

    /**
     * PLAN-I §7 AC-18's size.
     *
     * @return self
     */
    public static function full(): self
    {
        return new self(10000, 230, 3700, 40);
    }

    /**
     * The same shape at about 1/50: two wildcards on each of the 40 segments.
     *
     * @return self
     */
    public static function reduced(): self
    {
        return new self(200, 5, 80, 40);
    }

    /**
     * How many rules the set holds.
     *
     * @return int
     */
    public function count(): int
    {
        return $this->exact + $this->wildcards;
    }

    /**
     * The rules' data, for ManagesRules::rule().
     *
     * @param string $prefix
     * @param int $storeId The store view every rule is for
     * @return \Generator<int, array<string, mixed>>
     */
    public function rules(string $prefix, int $storeId): \Generator
    {
        for ($n = 1; $n <= $this->exact - $this->notFoundOnly; $n++) {
            yield $this->data($prefix . 'x/' . $n, $prefix . 'new/x/' . $n, false, $storeId);
        }
        for ($n = 1; $n <= $this->notFoundOnly; $n++) {
            yield $this->data($prefix . 'gone/' . $n, $prefix . 'new/gone/' . $n, true, $storeId);
        }
        for ($n = 1; $n <= $this->wildcards; $n++) {
            $segment = ($n - 1) % $this->segments + 1;
            yield $this->data(
                $this->wildcardStem($prefix, $segment, $n) . '*',
                $prefix . 'new/s' . $segment . '/w' . $n . '/$1',
                false,
                $storeId
            );
        }
    }

    /**
     * The always-apply exact path number n.
     *
     * @param string $prefix
     * @param int $n
     * @return string
     */
    public function exactPath(string $prefix, int $n): string
    {
        return $prefix . 'x/' . $n;
    }

    /**
     * A path the wildcard number n matches, its capture being the tail given.
     *
     * @param string $prefix
     * @param int $n
     * @param string $tail
     * @return string
     */
    public function wildcardPath(string $prefix, int $n, string $tail): string
    {
        return $this->wildcardStem($prefix, ($n - 1) % $this->segments + 1, $n) . $tail;
    }

    /**
     * The wildcard number n's target for a capture.
     *
     * @param string $prefix
     * @param int $n
     * @param string $tail
     * @return string
     */
    public function wildcardTarget(string $prefix, int $n, string $tail): string
    {
        return $prefix . 'new/s' . (($n - 1) % $this->segments + 1) . '/w' . $n . '/' . $tail;
    }

    /**
     * The literal part of wildcard number n.
     *
     * @param string $prefix
     * @param int $segment
     * @param int $n
     * @return string
     */
    private function wildcardStem(string $prefix, int $segment, int $n): string
    {
        return $prefix . 's' . $segment . '/w' . $n . '/';
    }

    /**
     * One rule's data.
     *
     * @param string $requestPath
     * @param string $targetPath
     * @param bool $notFoundOnly
     * @param int $storeId
     * @return array<string, mixed>
     */
    private function data(string $requestPath, string $targetPath, bool $notFoundOnly, int $storeId): array
    {
        return [
            RedirectInterface::REQUEST_PATH   => $requestPath,
            RedirectInterface::TARGET_PATH    => $targetPath,
            RedirectInterface::NOT_FOUND_ONLY => $notFoundOnly,
            RedirectInterface::STORE_IDS      => [$storeId],
        ];
    }
}

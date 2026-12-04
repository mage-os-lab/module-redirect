<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Redirect;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Framework\Serialize\SerializerInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;

/**
 * What a store view has to match against, per stage, kept in the "Redirect Rules" cache so the
 * storefront doesn't ask the database for it (PLAN-I §6.4 step 5, AC-18).
 *
 * One cache entry per store view, stage and case setting holds:
 * - whether any active exact rule exists — without one the exact lookup is skipped, and without
 *   any rule at all a request costs no query;
 * - every active pattern rule, compiled, in precedence order: longest literal prefix, then fewest
 *   `*`, then a rule for the store view before one for all store views, then the lower priority
 *   number (`sort_order`), then the lowest ID;
 * - the patterns grouped by first literal segment, so a request is tested only against those that
 *   could match it.
 *
 * Entries carry the cache type's tag; any rule change cleans the whole type (B3's
 * `CleanAfterRulesChanged`), so there is never a stale entry to find by key. Matching ignores
 * expiry, so nothing here depends on the clock. Each pattern's `regex` entry is its compiled form
 * from Pattern::compile() (a literal list; the key keeps its name, no regular expression is run).
 *
 * get() keeps what it read for the rest of the request; load() never does, for the long-lived
 * processes (Seo's sitemap consumer) that must see a change made by another process.
 *
 * @phpstan-import-type RuleRow from Lookup
 * @phpstan-type PatternRule array{
 *     redirect_id: int,
 *     request_path: string,
 *     target_type: string,
 *     target_path: string|null,
 *     target_entity_id: int|null,
 *     redirect_type: int,
 *     source: string,
 *     sort_order: int,
 *     store_id: int,
 *     regex: string,
 *     query: bool
 * }
 * @phpstan-type Index array{
 *     format: int,
 *     exact: bool,
 *     patterns: list<PatternRule>,
 *     groups: array<string, list<int>>,
 *     leading: list<int>
 * }
 */
class PatternIndex implements ResetAfterRequestInterface
{
    /**
     * The entry layout; an entry written in another layout is rebuilt rather than misread.
     *
     * 3: each pattern also holds its `sort_order`, which the order of the list depends on.
     */
    public const FORMAT = 3;

    /**
     * Entries read in this request, by cache key.
     *
     * @var array<string, array<string, mixed>>
     * @phpstan-var array<string, Index>
     */
    private array $memo = [];

    /**
     * @param RedirectRules $cache
     * @param Lookup $lookup
     * @param Pattern $pattern
     * @param PathNormaliser $normaliser
     * @param SerializerInterface $serializer
     */
    public function __construct(
        private readonly RedirectRules $cache,
        private readonly Lookup $lookup,
        private readonly Pattern $pattern,
        private readonly PathNormaliser $normaliser,
        private readonly SerializerInterface $serializer
    ) {
    }

    /**
     * The index for a store view and stage, read once per request.
     *
     * @param int $storeId
     * @param string $stage RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND
     * @param bool $caseSensitive
     * @return mixed[]
     * @phpstan-return Index
     */
    public function get(int $storeId, string $stage, bool $caseSensitive): array
    {
        $key = $this->cacheKey($storeId, $stage, $caseSensitive);
        if (!isset($this->memo[$key])) {
            $this->memo[$key] = $this->load($storeId, $stage, $caseSensitive);
        }

        return $this->memo[$key];
    }

    /**
     * The index for a store view and stage, never kept in this object.
     *
     * Read from the cache; built from the database and stored there on a miss. A rule change can
     * land while the build is reading the database, and its clean would then be followed by a save
     * of what the build read before it: the generation token (written by every clean) is read
     * before the database and again before the save, and the entry is saved only if it didn't change.
     * An unsaved entry costs the next request one more build, nothing else.
     *
     * @param int $storeId
     * @param string $stage RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND
     * @param bool $caseSensitive
     * @return mixed[]
     * @phpstan-return Index
     */
    public function load(int $storeId, string $stage, bool $caseSensitive): array
    {
        $notFoundOnly = $this->notFoundOnly($stage);
        $key          = $this->cacheKey($storeId, $stage, $caseSensitive);
        $cached       = $this->cache->load($key);
        if (\is_string($cached) && $cached !== '') {
            $index = $this->serializer->unserialize($cached);
            if (\is_array($index) && ($index['format'] ?? null) === self::FORMAT) {
                /** @phpstan-var Index $index */
                return $index;
            }
        }
        $token = $this->cache->load(RedirectRules::GENERATION_KEY);
        if (!\is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(8));
            $this->cache->save($token, RedirectRules::GENERATION_KEY);
        }
        $index = $this->build($storeId, $notFoundOnly, $caseSensitive);
        if ($this->cache->load(RedirectRules::GENERATION_KEY) === $token) {
            $this->cache->save((string) $this->serializer->serialize($index), $key);
        }

        return $index;
    }

    /**
     * Whether the store view has any active rule for the stage.
     *
     * @param mixed[] $index
     * @phpstan-param Index $index
     * @return bool
     */
    public function hasRules(array $index): bool
    {
        return $index['exact'] || $index['patterns'] !== [];
    }

    /**
     * Whether the store view has any active exact rule for the stage.
     *
     * @param mixed[] $index
     * @phpstan-param Index $index
     * @return bool
     */
    public function hasExactRules(array $index): bool
    {
        return $index['exact'];
    }

    /**
     * The patterns that could match a decoded request path, best first.
     *
     * Those of its first segment and of the leading group, merged in precedence order.
     *
     * @param mixed[] $index
     * @param string $decodedPath
     * @param bool $caseSensitive As the index was built
     * @phpstan-param Index $index
     * @return mixed[]
     * @phpstan-return list<PatternRule>
     */
    public function candidates(array $index, string $decodedPath, bool $caseSensitive): array
    {
        $group     = $this->pattern->groupOfRequest($decodedPath, $caseSensitive);
        $positions = array_unique([...($index['groups'][$group] ?? []), ...$index['leading']]);
        sort($positions);

        $candidates = [];
        foreach ($positions as $position) {
            $candidates[] = $index['patterns'][$position];
        }

        return $candidates;
    }

    /**
     * Forget what this request read, so the next request reads the cache again.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->memo = [];
    }

    /**
     * Build the index from the database: two queries.
     *
     * @param int $storeId
     * @param bool $notFoundOnly The stage
     * @param bool $caseSensitive
     * @return mixed[]
     * @phpstan-return Index
     */
    private function build(int $storeId, bool $notFoundOnly, bool $caseSensitive): array
    {
        $patterns     = [];
        $groups       = [];
        $leading      = [];
        $seen         = [];
        foreach ($this->rank($this->lookup->findPatterns($storeId, $notFoundOnly)) as $row) {
            // A rule linked to the store view and to all store views comes back twice; the ranking
            // put the store view's row first, and that is the one kept.
            if (isset($seen[$row['redirect_id']])) {
                continue;
            }
            $seen[$row['redirect_id']] = true;

            $position   = \count($patterns);
            $patterns[] = $row + [
                'regex' => $this->pattern->compile($row['request_path'], $caseSensitive),
                'query' => $this->pattern->hasQuery($row['request_path']),
            ];
            $group = $this->pattern->groupOf($row['request_path'], $caseSensitive);
            if ($group === null) {
                $leading[] = $position;
            } else {
                $groups[$group][] = $position;
            }
        }

        return [
            'format'   => self::FORMAT,
            'exact'    => $this->lookup->hasExactRules($storeId, $notFoundOnly),
            'patterns' => $patterns,
            'groups'   => $groups,
            'leading'  => $leading,
        ];
    }

    /**
     * Pattern rules in precedence order (§6.4 step 5).
     *
     * Rows hold the rule's store link: a non-zero store ID is the store view itself, 0 is all store
     * views. Longest literal prefix, then fewest `*`, then the store view before all store views,
     * then the lower priority number, then the lowest ID: specificity decides first and the
     * priority only separates rules that tie on it.
     *
     * @param mixed[] $rows
     * @phpstan-param list<RuleRow> $rows
     * @return mixed[]
     * @phpstan-return list<RuleRow>
     */
    private function rank(array $rows): array
    {
        $keyed = [];
        foreach ($rows as $row) {
            $keyed[] = [
                'row' => $row,
                'key' => [
                    -mb_strlen($this->normaliser->literalPrefix($row['request_path']), 'UTF-8'),
                    $this->pattern->wildcardCount($row['request_path']),
                    $row['store_id'] === 0 ? 1 : 0,
                    $row['sort_order'],
                    $row['redirect_id'],
                ],
            ];
        }
        usort($keyed, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return array_column($keyed, 'row');
    }

    /**
     * Whether a stage is the not-found stage; anything but the two stages is a caller's mistake.
     *
     * @param string $stage
     * @return bool
     */
    private function notFoundOnly(string $stage): bool
    {
        return match ($stage) {
            RedirectMatcherInterface::STAGE_ALWAYS    => false,
            RedirectMatcherInterface::STAGE_NOT_FOUND => true,
            default => throw new \InvalidArgumentException(\sprintf('Unknown redirect stage "%s".', $stage)),
        };
    }

    /**
     * The cache key of an entry: one per store view, stage and case setting.
     *
     * @param int $storeId
     * @param string $stage
     * @param bool $caseSensitive
     * @return string
     */
    private function cacheKey(int $storeId, string $stage, bool $caseSensitive): string
    {
        return 'mageos_redirect_index_' . $storeId . '_' . $stage . '_' . ($caseSensitive ? 'cs' : 'ci');
    }
}

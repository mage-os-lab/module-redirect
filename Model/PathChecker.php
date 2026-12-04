<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Pattern;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;

/**
 * Which of many storefront paths an active always-apply rule redirects, in one store view
 * (PLAN-I §6.10) — so MageOS_Seo's sitemap and hreflang output can leave them out.
 *
 * It applies the matcher's own steps 1, 3, 4 and 5 (the off switch, the candidates, exact rules,
 * patterns) with an empty query, so a query-specific rule never matches, and it doesn't resolve
 * targets: a rule whose target can't be resolved still counts, because a target that can't be
 * reached is a misconfiguration the matcher already logs, not a reason to list the URL.
 *
 * Cost per call: 0 queries when redirects are off in the store view or it has no active
 * always-apply rule; otherwise one query for every path's exact candidates together (none when the
 * store view has only patterns), and the patterns from the rule cache.
 *
 * It keeps nothing between calls: it runs inside Seo's long-lived sitemap consumer, which must see
 * a rule saved by another process on its next call. So it reads the rule cache through
 * PatternIndex::load(), never the request-scoped get().
 *
 * @phpstan-import-type Index from PatternIndex
 */
class PathChecker
{
    /**
     * @param Config $config
     * @param PathNormaliser $normaliser
     * @param Lookup $lookup
     * @param PatternIndex $patternIndex
     * @param Pattern $pattern
     */
    public function __construct(
        private readonly Config $config,
        private readonly PathNormaliser $normaliser,
        private readonly Lookup $lookup,
        private readonly PatternIndex $patternIndex,
        private readonly Pattern $pattern
    ) {
    }

    /**
     * The paths an active always-apply rule matches in the store view.
     *
     * @param string[] $paths Storefront paths relative to the store view's base URL, as a sitemap
     *                        item's getUrl() gives them ('' is the home page); anything from a `?`
     *                        on is ignored
     * @param int $storeId
     * @return string[] The redirected paths, as given, without duplicates, in the order given
     */
    public function redirected(array $paths, int $storeId): array
    {
        if ($paths === [] || !$this->config->isEnabled($storeId)) {
            return [];
        }
        $caseSensitive = $this->config->isCaseSensitive($storeId);
        $index         = $this->patternIndex->load($storeId, RedirectMatcherInterface::STAGE_ALWAYS, $caseSensitive);
        if (!$this->patternIndex->hasRules($index)) {
            return [];
        }

        $paths       = array_values(array_unique($paths));
        $redirected  = array_fill(0, \count($paths), false);
        $byCandidate = [];
        $candidates  = [];
        foreach ($paths as $position => $path) {
            foreach ($this->normaliser->requestCandidates($this->withoutQuery($path), '') as $candidate) {
                $byCandidate[$this->fold($candidate, $caseSensitive)][] = $position;
                $candidates[] = $candidate;
            }
        }

        if ($this->patternIndex->hasExactRules($index)) {
            foreach ($this->lookup->findExact($candidates, $storeId, false) as $row) {
                foreach ($byCandidate[$this->fold($row['request_path'], $caseSensitive)] ?? [] as $position) {
                    $redirected[$position] = true;
                }
            }
        }

        $result = [];
        foreach ($paths as $position => $path) {
            if ($redirected[$position] || $this->matchesPattern($index, $path, $caseSensitive)) {
                $result[] = $path;
            }
        }

        return $result;
    }

    /**
     * Whether a pattern without a query part matches the path.
     *
     * @param mixed[] $index
     * @param string $path
     * @param bool $caseSensitive
     * @phpstan-param Index $index
     * @return bool
     */
    private function matchesPattern(array $index, string $path, bool $caseSensitive): bool
    {
        if ($index['patterns'] === []) {
            return false;
        }
        $decodedPath = $this->normaliser->decodedPath($this->withoutQuery($path));
        foreach ($this->patternIndex->candidates($index, $decodedPath, $caseSensitive) as $pattern) {
            if (!$pattern['query'] && $this->pattern->captures($pattern['regex'], $decodedPath) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A path without any `?query` part: the check is on the path alone.
     *
     * @param string $path
     * @return string
     */
    private function withoutQuery(string $path): string
    {
        return explode('?', $path, 2)[0];
    }

    /**
     * A candidate in the form a database row is attributed to it by.
     *
     * The database compares through its case-insensitive collation; PHP's nearest equivalent is
     * lower-casing both sides (docs/matching.md says where they differ). With case-sensitive
     * matching, the byte-exact form, as the matcher's own check.
     *
     * @param string $candidate
     * @param bool $caseSensitive
     * @return string
     */
    private function fold(string $candidate, bool $caseSensitive): string
    {
        return $caseSensitive ? $candidate : mb_strtolower($candidate, 'UTF-8');
    }
}

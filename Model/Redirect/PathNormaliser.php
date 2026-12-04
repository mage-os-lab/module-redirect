<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Redirect;

/**
 * Turns a rule's request path into the form it is stored and matched in, and a request into the
 * forms it is looked up by.
 *
 * One place for the stored form, so a rule saved from the admin, REST or an import is found by the
 * same lookup: no leading or trailing `/`, surrounding whitespace removed, `**` collapsed to `*`, and
 * the parameters of a `?query` part sorted, so `?b=2&a=1` and `?a=1&b=2` are one rule (PLAN-I §6.4).
 *
 * The request side (§6.4 step 3) lives here too, because it has to agree with the stored form
 * character for character: the same trimming, the same query sorting.
 */
class PathNormaliser
{
    /**
     * What is trimmed from both ends of a path: whitespace and slashes, in any mix.
     */
    private const TRIM = " \t\n\r\0\x0B/";

    /**
     * The stored form of a request path.
     *
     * @param string $requestPath As entered: may have slashes around it, `**`, and one `?query`
     * @return string
     */
    public function normalise(string $requestPath): string
    {
        $collapsed = (string) preg_replace('/\*{2,}/', '*', trim($requestPath));
        $parts     = explode('?', $collapsed, 2);
        $path      = $this->trimPath($parts[0]);
        $query     = isset($parts[1]) ? $this->sortQuery($parts[1]) : '';

        return $query === '' ? $path : $path . '?' . $query;
    }

    /**
     * Whether a normalised path is a pattern (holds `*`).
     *
     * A `*` anywhere counts, the query part included: the whole stored path is what the pattern is
     * compiled from.
     *
     * @param string $normalised
     * @return bool
     */
    public function isWildcard(string $normalised): bool
    {
        return str_contains($normalised, '*');
    }

    /**
     * The text before a normalised path's first `*`; the whole path when it has none.
     *
     * Orders patterns by specificity and narrows the page purge for a pattern to the URLs it can
     * cover.
     *
     * @param string $normalised
     * @return string
     */
    public function literalPrefix(string $normalised): string
    {
        $prefix = strstr($normalised, '*', true);

        return $prefix === false ? $normalised : $prefix;
    }

    /**
     * The strings a request is looked up by among exact rules (§6.4 step 3).
     *
     * The path as requested and as decoded, each trimmed, then — when the request has a query —
     * each again with the sorted query appended, which is what a query-specific rule is stored as.
     * Duplicates are dropped, so a path with nothing encoded costs no extra comparison.
     *
     * @param string $path The request path, relative to the store view's base URL
     * @param string $query The query string without `?`, or ''
     * @return string[]
     */
    public function requestCandidates(string $path, string $query): array
    {
        $paths      = array_values(array_unique([$this->trimPath($path), $this->decodedPath($path)]));
        $candidates = $paths;
        $sorted     = $this->sortQuery($query);
        if ($sorted !== '') {
            foreach ($paths as $candidate) {
                $candidates[] = $candidate . '?' . $sorted;
            }
        }

        return $candidates;
    }

    /**
     * The request path decoded and trimmed.
     *
     * What patterns match against (§6.4 step 5), and what the automatic product redirect looks up
     * (§6.13). Decoded with rawurldecode(), not urldecode(): in a path `+` is a plus sign, not a space.
     *
     * @param string $path
     * @return string
     */
    public function decodedPath(string $path): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- §6.4 matches the decoded path, `+` kept
        return $this->trimPath(rawurldecode($path));
    }

    /**
     * A query string with its parameters in a fixed order, empty parameters dropped.
     *
     * Parameters are compared as written (still encoded), sorted as whole `name=value` strings, so
     * repeated names keep a fixed order too. Rule and request go through this same function, which
     * is all the order has to satisfy.
     *
     * @param string $query Without `?`, or ''
     * @return string
     */
    public function sortQuery(string $query): string
    {
        $parameters = array_values(array_filter(
            explode('&', trim($query)),
            static fn (string $parameter): bool => $parameter !== ''
        ));
        sort($parameters, SORT_STRING);

        return implode('&', $parameters);
    }

    /**
     * A path without whitespace or slashes at either end.
     *
     * @param string $path
     * @return string
     */
    private function trimPath(string $path): string
    {
        return trim($path, self::TRIM);
    }
}

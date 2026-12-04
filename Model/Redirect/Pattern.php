<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Redirect;

/**
 * What a `*` in a request path means, in one place (PLAN-I §6.4 step 5).
 *
 * A pattern `L0*L1*…*Lk` matches the decoded request path when the path starts with `L0`, ends with
 * `Lk`, and each middle literal is found at its leftmost position after the previous one; each `*`
 * is the text between, a capture for `$1…$n` in the target. That is what an anchored lazy regular
 * expression `^L0(.*?)L1(.*?)…$` would capture, found in linear time: leftmost placement is
 * complete for patterns of `*` and literals, so no request path can make matching backtrack, and
 * there is no regular expression to fail silently on a long path. Everything else in the pattern
 * is literal. Without case-sensitive matching case is ignored (Unicode simple case folding, which
 * never changes a string's length in characters), as the exact lookup does through the database
 * collation.
 *
 * A pattern with a `?query` part is matched against the decoded path, `?`, and the request's
 * sorted query string — so it only ever matches a request that has a query.
 *
 * Patterns are grouped by their first path segment when that segment is literal, so a request is
 * only tested against the patterns that could match it: those of its own first segment, and those
 * whose first segment holds a `*` (the leading group).
 */
class Pattern
{
    /**
     * What a normalised pattern compiles to: its literals, folded when case is ignored, as JSON.
     *
     * A string, so it survives the rule cache's serializer. Not a regular expression.
     *
     * @param string $normalised The stored request path
     * @param bool $caseSensitive
     * @return string
     */
    public function compile(string $normalised, bool $caseSensitive): string
    {
        $literals = array_map(
            fn (string $literal): string => $caseSensitive ? $literal : $this->foldCase($literal),
            explode('*', $normalised)
        );

        return (string) json_encode(
            ['ci' => !$caseSensitive, 'literals' => $literals],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * The captures of a compiled pattern over a subject, in order; null when it doesn't match.
     *
     * A subject that isn't valid UTF-8 matches nothing; the matcher logs that once.
     *
     * @param string $compiled From compile()
     * @param string $subject
     * @return string[]|null
     * @phpstan-return list<string>|null
     */
    public function captures(string $compiled, string $subject): ?array
    {
        $spec     = json_decode($compiled, true);
        $readable = \is_array($spec) && isset($spec['ci'], $spec['literals'])
            && \is_array($spec['literals']) && $spec['literals'] !== [];
        if (!$readable || !mb_check_encoding($subject, 'UTF-8')) {
            return null;
        }
        /** @var list<string> $literals */
        $literals = array_values($spec['literals']);
        $folded   = $spec['ci'] ? $this->foldCase($subject) : $subject;
        $length   = mb_strlen($folded, 'UTF-8');

        if (\count($literals) === 1) {
            return $folded === $literals[0] ? [] : null;
        }

        $first = $literals[0];
        $last  = $literals[\count($literals) - 1];
        $firstLength = mb_strlen($first, 'UTF-8');
        $lastLength  = mb_strlen($last, 'UTF-8');
        $end         = $length - $lastLength;
        $fits        = $end >= $firstLength
            && mb_substr($folded, 0, $firstLength, 'UTF-8') === $first
            && mb_substr($folded, $end, null, 'UTF-8') === $last;
        if (!$fits) {
            return null;
        }

        // Each middle literal at its leftmost position after the previous one, inside the room the
        // last literal leaves. The captures are the stretches between, cut from the original subject.
        $captures = [];
        $position = $firstLength;
        foreach (\array_slice($literals, 1, -1) as $literal) {
            $found = $literal === '' ? $position : mb_strpos($folded, $literal, $position, 'UTF-8');
            if ($found === false || $found + mb_strlen($literal, 'UTF-8') > $end) {
                return null;
            }
            $captures[] = mb_substr($subject, $position, $found - $position, 'UTF-8');
            $position   = $found + mb_strlen($literal, 'UTF-8');
        }
        $captures[] = mb_substr($subject, $position, $end - $position, 'UTF-8');

        return $captures;
    }

    /**
     * Whether a normalised pattern has a `?query` part, and so needs a request with a query.
     *
     * @param string $normalised
     * @return bool
     */
    public function hasQuery(string $normalised): bool
    {
        return str_contains($normalised, '?');
    }

    /**
     * How many `*` a pattern holds: fewer is more specific (§6.4 step 5).
     *
     * @param string $normalised
     * @return int
     */
    public function wildcardCount(string $normalised): int
    {
        return substr_count($normalised, '*');
    }

    /**
     * The group a pattern belongs to: its first path segment when that holds no `*`.
     *
     * Null for the leading group, which every request is tested against.
     *
     * @param string $normalised
     * @param bool $caseSensitive
     * @return string|null
     */
    public function groupOf(string $normalised, bool $caseSensitive): ?string
    {
        $segment = explode('/', explode('?', $normalised, 2)[0], 2)[0];

        return str_contains($segment, '*') ? null : $this->fold($segment, $caseSensitive);
    }

    /**
     * The group a decoded request path is looked up in: its first segment.
     *
     * @param string $decodedPath
     * @param bool $caseSensitive
     * @return string
     */
    public function groupOfRequest(string $decodedPath, bool $caseSensitive): string
    {
        return $this->fold(explode('/', $decodedPath, 2)[0], $caseSensitive);
    }

    /**
     * A string with its case folded, character for character.
     *
     * Simple folding maps one character to one, so a position in the folded string is the same
     * position in the original; full lowercasing ("İ" becomes two characters) would not.
     *
     * @param string $text
     * @return string
     */
    private function foldCase(string $text): string
    {
        return mb_convert_case($text, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }

    /**
     * A group key in the case it is compared in.
     *
     * @param string $segment
     * @param bool $caseSensitive
     * @return string
     */
    private function fold(string $segment, bool $caseSensitive): string
    {
        return $caseSensitive ? $segment : mb_strtolower($segment, 'UTF-8');
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Redirect;

use MageOS\Redirect\Model\Redirect\Pattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a `*` matches, and which patterns a request is tested against (PLAN-I §6.4 step 5, AC-4).
 */
class PatternTest extends TestCase
{
    /**
     * The state of the generator the comparison test draws its patterns and paths from.
     *
     * @var int
     */
    private int $seed = 0;

    /**
     * @dataProvider patternMatches
     * @param string $pattern
     * @param bool $caseSensitive
     * @param string $subject
     * @param string[]|null $captures
     */
    #[DataProvider('patternMatches')]
    public function testCaptures(string $pattern, bool $caseSensitive, string $subject, ?array $captures): void
    {
        $matcher = new Pattern();

        $this->assertSame($captures, $matcher->captures($matcher->compile($pattern, $caseSensitive), $subject));
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string, 3: string[]|null}>
     */
    public static function patternMatches(): array
    {
        return [
            'one segment'                => ['old-cat/*', false, 'old-cat/shoes', ['shoes']],
            'star crosses slashes'       => ['old-cat/*', false, 'old-cat/shoes/red', ['shoes/red']],
            'needs the slash'            => ['old-cat/*', false, 'old-cat', null],
            'anchored at the start'      => ['old-cat/*', false, 'x/old-cat/shoes', null],
            'anchored at the end'        => ['*/old', false, 'a/old/b', null],
            'two stars, first is lazy'   => ['a/*/b/*', false, 'a/x/b/y/b/z', ['x', 'y/b/z']],
            'star matches nothing'       => ['old*', false, 'old', ['']],
            'bare star'                  => ['*', false, 'any/path', ['any/path']],
            'insensitive by default'     => ['Old/*', false, 'old/X', ['X']],
            'case-sensitive'             => ['Old/*', true, 'old/x', null],
            'case-sensitive, same case'  => ['Old/*', true, 'Old/x', ['x']],
            'unicode case folding'       => ['CAFÉ/*', false, 'café/x', ['x']],
            'dot is literal'             => ['a.b/*', false, 'axb/c', null],
            'brackets are literal'       => ['a(b)/*', false, 'a(b)/c', ['c']],
            'delimiter is literal'       => ['a#b/*', false, 'a#b/c', ['c']],
            'newline is covered'         => ['a/*', false, "a/x\ny", ["x\ny"]],
            'invalid UTF-8 never matches' => ['a/*', false, "a/\xFF", null],
            'query pattern'              => ['p?x=*', false, 'p?x=1', ['1']],
            'question mark is literal'   => ['p?x=*', false, 'pax=1', null],
        ];
    }

    public function testTheCompiledFormIsTheLiteralsFoldedWhenCaseIsIgnored(): void
    {
        $pattern = new Pattern();

        $this->assertSame(
            ['ci' => true, 'literals' => ['blog/', 'é']],
            json_decode($pattern->compile('Blog/*É', false), true)
        );
        $this->assertSame(
            ['ci' => false, 'literals' => ['Blog/', 'É']],
            json_decode($pattern->compile('Blog/*É', true), true)
        );
    }

    public function testTheCompiledFormIsExactlyThisJson(): void
    {
        $pattern = new Pattern();

        $this->assertSame('{"ci":true,"literals":["blog/","é"]}', $pattern->compile('Blog/*É', false));
        $this->assertSame('{"ci":false,"literals":["a/b","é"]}', $pattern->compile('a/b*é', true));
    }

    public function testInvalidUtf8InARuleIsSubstitutedNotLost(): void
    {
        $this->assertSame(
            "{\"ci\":false,\"literals\":[\"a\u{FFFD}\",\"b\"]}",
            (new Pattern())->compile("a\xFF*b", true)
        );
    }

    public function testAMiddleLiteralThatOverlapsTheLastOneIsNoMatch(): void
    {
        $pattern = new Pattern();

        $this->assertNull($pattern->captures($pattern->compile('*xy*y', false), 'xy'));
        $this->assertSame(['', ''], $pattern->captures($pattern->compile('*xy*y', false), 'xyy'));
    }

    public function testAnEntryMissingItsCaseFlagMatchesNothing(): void
    {
        $this->assertNull((new Pattern())->captures('{"literals":["a","b"]}', 'axb'));
    }

    public function testLiteralsStoredWithGapsInTheirKeysAreStillRead(): void
    {
        $this->assertSame(
            ['x'],
            (new Pattern())->captures('{"ci":false,"literals":{"1":"a","3":"b"}}', 'axb')
        );
    }

    public function testAnUnreadableCompiledFormMatchesNothing(): void
    {
        $pattern = new Pattern();

        $this->assertNull($pattern->captures('#^blog/(.*?)$#sui', 'blog/x'), 'An entry in the old, regex layout.');
        $this->assertNull($pattern->captures('', 'blog/x'));
        $this->assertNull($pattern->captures('{"ci":false,"literals":[]}', 'blog/x'));
    }

    /**
     * The linear matcher must capture exactly what the lazy, anchored regular expression it replaced
     * captured: the same patterns and paths, the same answers, null included.
     *
     * The old expression is kept here as the oracle only. It is anchored with `D` (no match before a
     * trailing newline): the old `$` also matched before one, which is an accident of the dollar, not
     * a rule, and a path has its newlines trimmed before it is matched anyway.
     *
     * @dataProvider caseModes
     * @param bool $caseSensitive
     */
    #[DataProvider('caseModes')]
    public function testItCapturesWhatTheLazyRegularExpressionCaptured(bool $caseSensitive): void
    {
        $this->seed = 20261113;
        $pattern    = new Pattern();
        $tokens  = ['a', 'A', 'b', 'B', 'ab', '/', '//', '.', '.html', '?', '?q=1', 'x/y', 'é', 'É', 'ü', 'Ü', 'ß',
            '日', '本', '日本', 'Ω', 'ω', '%', ' ', "\n", '*'];
        $compared = 0;
        $matched  = 0;
        for ($i = 0; $i < 1500; $i++) {
            $normalised = $this->randomPattern($tokens);
            $compiled   = $pattern->compile($normalised, $caseSensitive);
            $regex      = $this->oldRegex($normalised, $caseSensitive);
            foreach ($this->subjectsFor($normalised, $tokens) as $subject) {
                $expected = preg_match($regex, $subject, $found) === 1 ? \array_slice($found, 1) : null;

                $this->assertSame(
                    $expected,
                    $pattern->captures($compiled, $subject),
                    \sprintf(
                        'Pattern %s, subject %s, %s.',
                        json_encode($normalised),
                        json_encode($subject),
                        $caseSensitive ? 'case-sensitive' : 'ignoring case'
                    )
                );
                $compared++;
                $matched += $expected === null ? 0 : 1;
            }
        }
        $this->assertGreaterThan(5000, $compared);
        $this->assertGreaterThan(1000, $matched, 'The generated set must hold plenty of matches, not only misses.');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function caseModes(): array
    {
        return ['ignoring case' => [false], 'case-sensitive' => [true]];
    }

    /**
     * Cases the generated set might not reach, against the same oracle.
     *
     * @dataProvider handPickedPairs
     * @param string $normalised
     * @param string $subject
     */
    #[DataProvider('handPickedPairs')]
    public function testItAgreesWithTheRegularExpressionOnTheAwkwardCases(string $normalised, string $subject): void
    {
        $pattern = new Pattern();
        foreach ([false, true] as $caseSensitive) {
            $regex    = $this->oldRegex($normalised, $caseSensitive);
            $expected = preg_match($regex, $subject, $found) === 1 ? \array_slice($found, 1) : null;

            $this->assertSame(
                $expected,
                $pattern->captures($pattern->compile($normalised, $caseSensitive), $subject)
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function handPickedPairs(): array
    {
        return [
            'adjacent literals'                 => ['a*bc*d', 'a-bc-d'],
            'literal repeated, first is taken'  => ['a*b*c', 'a1b2b3c'],
            'literal repeated, suffix overlaps' => ['*ab*ab', 'xabyab'],
            'prefix and suffix overlap'         => ['ab*ba', 'aba'],
            'prefix and suffix share a letter'  => ['a*a', 'a'],
            'empty captures everywhere'         => ['a**b', 'ab'],
            'empty middle capture'              => ['a*b*c', 'abc'],
            'star at both ends'                 => ['*mid*', 'xmidy'],
            'query part'                        => ['p?x=*&y=*', 'p?x=1&y=2'],
            'query literal repeated'            => ['*?x=*', 'a?x=1?x=2'],
            'multibyte captures'                => ['日*本*', '日aa本bb'],
            'multibyte case folding'            => ['ÉCOLE/*', 'école/Ünï'],
            'a literal that folds to a capture' => ['a*É', 'aéÉ'],
            'long literal first'                => ['abc*abcabc', 'abcabcabcabc'],
        ];
    }

    /**
     * Matching is linear in the path, whatever the pattern: an 8 KB path that almost matches can't
     * make it backtrack (what a nested lazy regular expression could be made to do).
     *
     * @dataProvider adversarialPatterns
     * @param string $normalised
     * @param string $path
     */
    #[DataProvider('adversarialPatterns')]
    public function testAnAdversarialPathIsRefusedQuickly(string $normalised, string $path): void
    {
        $pattern = new Pattern();
        foreach ([false, true] as $caseSensitive) {
            $compiled = $pattern->compile($normalised, $caseSensitive);

            $started = hrtime(true);
            $result  = $pattern->captures($compiled, $path);
            $elapsed = (hrtime(true) - $started) / 1e6;

            $this->assertNull($result);
            $this->assertLessThan(50, $elapsed, \sprintf('%s took %.1f ms.', $normalised, $elapsed));
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function adversarialPatterns(): array
    {
        $path = str_repeat('a/', 4096);

        return [
            'two stars, no suffix'                    => ['*/*.html', $path],
            'five stars, no suffix'                   => ['*/*/*/*/*.html', $path],
            'five stars, suffix present, no literal'  => ['*/x/*/y/*/z/*/w/*.html', $path . '.html'],
            'five stars, every literal but the last'  => ['*a/*a/*a/*a/*b', $path],
        ];
    }

    /**
     * The lazy, anchored regular expression a pattern used to compile to (the oracle).
     *
     * @param string $normalised
     * @param bool $caseSensitive
     * @return string
     */
    private function oldRegex(string $normalised, bool $caseSensitive): string
    {
        $literals = array_map(
            static fn (string $literal): string => preg_quote($literal, '#'),
            explode('*', $normalised)
        );

        return '#^' . implode('(.*?)', $literals) . '$#suD' . ($caseSensitive ? '' : 'i');
    }

    /**
     * A pattern of up to five stars between random literals.
     *
     * @param string[] $tokens
     * @return string
     */
    private function randomPattern(array $tokens): string
    {
        $literals = [];
        for ($star = 0, $stars = $this->random(0, 5); $star <= $stars; $star++) {
            $literals[] = $this->randomText($tokens, 3);
        }

        return implode('*', $literals);
    }

    /**
     * Up to `$most` tokens joined, never a `*`.
     *
     * @param string[] $tokens
     * @param int $most
     * @return string
     */
    private function randomText(array $tokens, int $most): string
    {
        $text = '';
        for ($n = $this->random(0, $most); $n > 0; $n--) {
            $token = $tokens[$this->random(0, \count($tokens) - 1)];
            $text .= $token === '*' ? '' : $token;
        }

        return $text;
    }

    /**
     * The next number of a fixed sequence from `$min` to `$max`, so a failure can be repeated.
     *
     * A linear congruential generator rather than PHP's own, whose sequence is not promised to stay
     * the same between versions.
     *
     * @param int $min
     * @param int $max
     * @return int
     */
    private function random(int $min, int $max): int
    {
        $this->seed = ($this->seed * 1103515245 + 12345) & 0x7fffffff;

        return $min + ($this->seed >> 8) % ($max - $min + 1);
    }

    /**
     * Subjects for a pattern: some built to match it, some random, some near misses.
     *
     * @param string $normalised
     * @param string[] $tokens
     * @return string[]
     */
    private function subjectsFor(string $normalised, array $tokens): array
    {
        $literals = explode('*', $normalised);
        $subjects = [
            $this->randomText($tokens, 8),
            $this->randomText($tokens, 14),
            $normalised,
            str_replace('*', '', $normalised),
        ];
        for ($variant = 0; $variant < 4; $variant++) {
            $built = $literals[0];
            for ($index = 1, $last = \count($literals); $index < $last; $index++) {
                $built .= $this->randomText($tokens, 4) . $literals[$index];
            }
            $subjects[] = $built;
            // The same, with the letters' case flipped, to reach the case-insensitive path.
            $subjects[] = strtr($built, ['a' => 'A', 'b' => 'B', 'é' => 'É', 'ü' => 'Ü', 'ω' => 'Ω', 'x' => 'X']);
            $subjects[] = $built . $this->randomText($tokens, 2);
        }

        return $subjects;
    }

    public function testQueryAndWildcardCount(): void
    {
        $pattern = new Pattern();

        $this->assertTrue($pattern->hasQuery('p?x=*'));
        $this->assertFalse($pattern->hasQuery('p/*'));
        $this->assertSame(2, $pattern->wildcardCount('a/*/b/*'));
        $this->assertSame(0, $pattern->wildcardCount('a/b'));
    }

    /**
     * @dataProvider patternGroups
     * @param string $normalised
     * @param bool $caseSensitive
     * @param string|null $group
     */
    #[DataProvider('patternGroups')]
    public function testGroupOf(string $normalised, bool $caseSensitive, ?string $group): void
    {
        $this->assertSame($group, (new Pattern())->groupOf($normalised, $caseSensitive));
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string|null}>
     */
    public static function patternGroups(): array
    {
        return [
            'literal first segment'      => ['blog/*', false, 'blog'],
            'folded when insensitive'    => ['Blog/*', false, 'blog'],
            'kept when case-sensitive'   => ['Blog/*', true, 'Blog'],
            'unicode folded'             => ['CAFÉ/*', false, 'café'],
            'star in the first segment'  => ['blog-*/post', false, null],
            'bare star'                  => ['*', false, null],
            'one segment with a star'    => ['old-*', false, null],
            'star only in the query'     => ['foo?x=*', false, 'foo'],
            'query on the home page'     => ['?x=*', false, ''],
        ];
    }

    public function testGroupOfRequest(): void
    {
        $pattern = new Pattern();

        $this->assertSame('blog', $pattern->groupOfRequest('Blog/post', false));
        $this->assertSame('Blog', $pattern->groupOfRequest('Blog/post', true));
        $this->assertSame('single', $pattern->groupOfRequest('single', false));
        $this->assertSame('', $pattern->groupOfRequest('', false));
    }
}

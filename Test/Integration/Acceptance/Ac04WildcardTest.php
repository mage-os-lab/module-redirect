<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;

/**
 * PLAN-I §7 AC-4: wildcards — `old-cat/*` → `new-cat/$1`; two `*` with lazy captures as §6.4. (U)
 *
 * §6.4 step 5: `*` matches any run of characters including `/`, lazily; each `*` is a capture; the
 * pattern is anchored. Step 6: captures are re-encoded per path segment.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac04WildcardTest extends MatcherTestCase
{
    /**
     * @return void
     */
    public function testACaptureCarriesTheRestOfThePathIntoTheTarget(): void
    {
        $rule = $this->rule([
            'request_path' => $this->prefix . 'old-cat/*',
            'target_path'  => $this->prefix . 'new-cat/$1',
        ]);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'old-cat/shoes/red'),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new-cat/shoes/red'
        );
    }

    /**
     * Two captures: the first stops at the first place the rest can match (lazy), the second runs to
     * the end (the pattern is anchored).
     *
     * @return void
     */
    public function testTwoCapturesAreLazy(): void
    {
        $rule = $this->rule([
            'request_path' => $this->prefix . 'a/*/b/*',
            'target_path'  => $this->prefix . 'x/$2/$1',
        ]);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'a/one/b/two/b/three'),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'x/two/b/three/one'
        );
    }

    /**
     * The pattern is anchored at both ends: a path with more before the literal part does not match.
     *
     * @return void
     */
    public function testThePatternIsAnchored(): void
    {
        $this->rule([
            'request_path' => $this->prefix . 'old-cat/*',
            'target_path'  => $this->prefix . 'new-cat/$1',
        ]);

        $this->assertNull($this->match('elsewhere/' . $this->prefix . 'old-cat/shoes'));
    }

    /**
     * Captures are taken from the decoded path and re-encoded per segment, so a space arrives encoded
     * and the slash between segments stays a slash.
     *
     * @return void
     */
    public function testCapturesAreReEncodedPerSegment(): void
    {
        $rule = $this->rule([
            'request_path' => $this->prefix . 'old-cat/*',
            'target_path'  => $this->prefix . 'new-cat/$1',
        ]);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'old-cat/a%20b/c'),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new-cat/a%20b/c'
        );
    }
}

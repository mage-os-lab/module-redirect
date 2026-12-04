<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;

/**
 * PLAN-I §7 AC-14, the rule cache: a wildcard rule saved → the compiled index is never stale. (L)
 *
 * §6.4 step 5 caches the compiled patterns per store view and stage in the "Redirect Rules" cache
 * type, cleaned on mageos_redirect_rules_changed; §6.13 caches there too whether a store view has any
 * active rule for a stage. Each test warms that cache with a first request, changes a rule through
 * the repository (committed, so the change event runs), and asks again in a new request: the cache is
 * kept between requests, only request-scoped state is reset, so a stale entry would answer.
 *
 * The cache type is disabled in the integration sandbox; with it disabled nothing is ever cached and
 * "never stale" would pass vacuously, so it is enabled for this class.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac14CompiledIndexTest extends MatcherTestCase
{
    /**
     * The first wildcard rule of a store view: before it, the store had no rules at all.
     *
     * @return void
     */
    public function testAWildcardSavedIntoAnEmptyStoreViewMatchesAtOnce(): void
    {
        $this->assertNull($this->match($this->prefix . 'a/x'), 'Warm: nothing matches yet.');

        $rule = $this->rule(['request_path' => $this->prefix . 'a/*', 'target_path' => $this->prefix . 'new-a/$1']);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'a/x'),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new-a/x'
        );
    }

    /**
     * A wildcard added beside one the cache already holds.
     *
     * @return void
     */
    public function testASecondWildcardIsAddedToAWarmIndex(): void
    {
        $first = $this->rule(['request_path' => $this->prefix . 'a/*', 'target_path' => $this->prefix . 'new-a/$1']);
        $this->assertSame((int) $first->getRedirectId(), $this->match($this->prefix . 'a/x')?->getRedirectId());

        $second = $this->rule(['request_path' => $this->prefix . 'b/*', 'target_path' => $this->prefix . 'new-b/$1']);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'b/y'),
            (int) $second->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new-b/y'
        );
        $this->assertSame((int) $first->getRedirectId(), $this->match($this->prefix . 'a/x')?->getRedirectId());
    }

    /**
     * A changed target, a changed pattern, deactivation, the stage moved, deletion: each shows in
     * the next request.
     *
     * @return void
     */
    public function testEveryChangeToAWildcardShowsInTheNextRequest(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'a/*', 'target_path' => $this->prefix . 'one/$1']);
        $id   = (int) $rule->getRedirectId();
        $base = $this->baseLinkUrl() . $this->prefix;
        $this->assertAnsweredBy($this->match($this->prefix . 'a/x'), $id, $base . 'one/x');

        $rule->setTargetPath($this->prefix . 'two/$1');
        $rule = $this->rules()->save($rule);
        $this->assertAnsweredBy($this->match($this->prefix . 'a/x'), $id, $base . 'two/x');

        $rule->setRequestPath($this->prefix . 'c/*');
        $rule = $this->rules()->save($rule);
        $this->assertNull($this->match($this->prefix . 'a/x'), 'The old pattern no longer matches.');
        $this->assertSame($id, $this->match($this->prefix . 'c/x')?->getRedirectId(), 'The new pattern matches.');

        $rule->setIsActive(false);
        $rule = $this->rules()->save($rule);
        $this->assertNull($this->match($this->prefix . 'c/x'), 'Deactivated.');

        $rule->setIsActive(true);
        $rule->setNotFoundOnly(true);
        $rule = $this->rules()->save($rule);
        $this->assertNull($this->match($this->prefix . 'c/x'), 'Moved out of the always stage.');
        $this->assertSame(
            $id,
            $this->match($this->prefix . 'c/x', '', null, RedirectMatcherInterface::STAGE_NOT_FOUND)?->getRedirectId(),
            'Moved into the not-found stage.'
        );

        $this->rules()->deleteById($id);
        $this->assertNull(
            $this->match($this->prefix . 'c/x', '', null, RedirectMatcherInterface::STAGE_NOT_FOUND),
            'Deleted.'
        );
    }

    /**
     * The same holds for an exact rule: "has this store view any always-apply rule" is cached too.
     *
     * @return void
     */
    public function testAnExactRuleSavedIntoAnEmptyStoreViewMatchesAtOnce(): void
    {
        $this->assertNull($this->match($this->prefix . 'old'), 'Warm: nothing matches yet.');

        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $this->assertSame((int) $rule->getRedirectId(), $this->match($this->prefix . 'old')?->getRedirectId());
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-20: worker safety — after _resetState() every request-scoped class holds nothing. (U)
 *
 * The classes are those §6.3 names: Model\Http\MatchHolder, Model\Matcher and
 * Model\Redirect\PatternIndex. A request is served from a rule (filling the holder and whatever the
 * matcher keeps), the request ends as a long-lived worker ends it (_resetState() on each shared
 * instance), and the module's API shows nothing left: the holder gives nothing and the matcher, asked
 * for an unmatched path, returns null. Each test makes at most one request. The redirect controller
 * reads only the holder: a request naming a target is a 404 (§6.3).
 *
 * The "Redirect Rules" cache type is disabled in the sandbox, so it is enabled: PatternIndex's
 * request-scoped state is only meaningful beside a cache that survives the request.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac20WorkerSafetyTest extends StorefrontTestCase
{
    /**
     * @dataProvider requestScopedClassNames
     * @param string $class
     * @return void
     */
    #[DataProvider('requestScopedClassNames')]
    public function testTheClassResetsAfterARequest(string $class): void
    {
        $this->assertTrue(
            is_subclass_of($class, ResetAfterRequestInterface::class),
            $class . ' must implement ResetAfterRequestInterface (PLAN-I §6.3).'
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requestScopedClassNames(): array
    {
        return [
            'MatchHolder'  => [MatchHolder::class],
            'Matcher'      => [Matcher::class],
            'PatternIndex' => [PatternIndex::class],
        ];
    }

    /**
     * One request is served from a rule; then the request ends as a worker ends it (_resetState() on
     * each request-scoped class) and the module's own API shows nothing of it left: the holder gives
     * nothing, and the matcher, asked through the contract for an unmatched path, answers null.
     *
     * The holder is emptied by the controller that sends the answer, so it is also filled by hand
     * with the match the matcher gave, to show that the reset is what empties it. Only one request is
     * made: a second dispatch in one integration test inherits core's request state, which says
     * nothing about this module.
     *
     * @dataProvider servedRules
     * @param string $pattern
     * @param string $requested
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('servedRules')]
    public function testAfterTheResetTheModulesRequestScopedClassesHoldNothing(
        string $pattern,
        string $requested,
        bool $notFoundOnly
    ): void {
        $this->rule([
            'request_path'   => $this->prefix . $pattern,
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => $notFoundOnly,
        ]);
        $this->assertRedirectsTo(
            $this->send($this->prefix . $requested),
            301,
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
        $storeId = $this->currentStoreId();
        $matcher = $this->_objectManager->get(RedirectMatcherInterface::class);
        $stage   = $notFoundOnly ? RedirectMatcherInterface::STAGE_NOT_FOUND : RedirectMatcherInterface::STAGE_ALWAYS;
        $held    = $matcher->match($this->prefix . $requested, '', $storeId, $stage);
        $this->assertNotNull($held, 'The rule matches before the reset.');
        $holder = $this->_objectManager->get(MatchHolder::class);
        $holder->hold($held);

        $this->endRequest();

        $this->assertNull($holder->take(), 'The holder holds nothing after the reset.');
        $this->assertNull(
            $matcher->match($this->prefix . 'unmatched', '', $storeId, $stage),
            'An unmatched path is unmatched after the reset.'
        );
        $this->assertNotNull(
            $matcher->match($this->prefix . $requested, '', $storeId, $stage),
            'The rule still matches: the reset ends the request, not the rule cache.'
        );
    }

    /**
     * The redirect controller answers only from the holder: with nothing held it is a 404, whatever
     * the request names (§6.3, the open-redirect point).
     *
     * @return void
     */
    public function testTheRedirectControllerIgnoresATargetInTheRequest(): void
    {
        $this->assertNotRedirected($this->send('mageos-redirect/redirect/index?url=//evil.example/'), 404);
    }

    /**
     * With nothing held and nothing in the request, the redirect controller is a 404 too.
     *
     * @return void
     */
    public function testTheRedirectControllerWithNothingHeldIsNotFound(): void
    {
        $this->assertNotRedirected($this->send('mageos-redirect/redirect/index'), 404);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function servedRules(): array
    {
        return [
            'exact, not-found-only'    => ['old', 'old', true],
            'wildcard, not-found-only' => ['old/*', 'old/a', true],
            'exact, always-apply'      => ['old', 'old', false],
            'wildcard, always-apply'   => ['old/*', 'old/a', false],
        ];
    }
}

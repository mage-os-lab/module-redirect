<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-1: an exact always-apply rule — GET /old → 301 to /new on the store's base URL; HEAD
 * the same; POST passes through untouched.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac01ExactRuleTest extends StorefrontTestCase
{
    /**
     * @dataProvider readMethods
     * @param string $method
     * @return void
     */
    #[DataProvider('readMethods')]
    public function testAGetOrHeadIsRedirectedToTheTargetOnTheStoresBaseUrl(string $method): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $response = $this->send($this->prefix . 'old', $method);

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function readMethods(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD']];
    }

    /**
     * Baseline for the test below: without a rule the POST is not redirected (a 404).
     *
     * @return void
     */
    public function testAPostWithoutARuleIsNotRedirected(): void
    {
        $this->assertNotRedirected($this->send($this->prefix . 'old', 'POST'), 404);
    }

    /**
     * A POST gets exactly what it got before the rule existed (the 404 asserted above): the rule is
     * for GET and HEAD only.
     *
     * @return void
     */
    public function testAPostPassesThroughUntouched(): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $this->assertNotRedirected($this->send($this->prefix . 'old', 'POST'), 404);
    }

    /**
     * The path the rule covers is not a page: without the rule it is a 404, so the 301 above is the
     * rule's.
     *
     * @return void
     */
    public function testWithoutTheRuleThePathIsNotFound(): void
    {
        $this->rule(['request_path' => $this->prefix . 'other', 'target_path' => $this->prefix . 'new']);

        $this->assertNotRedirected($this->send($this->prefix . 'old'), 404);
    }
}

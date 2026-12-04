<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §9 Phase 3b, item 2 / build detail B: a manual rule whose redirect_type was written as 303
 * straight into its row answers 303 See Other to the store's home page, whatever its target; an
 * automatic row holding 303 is invalid and does not redirect.
 *
 * The 303 is written through a connection call in the test (PriorityRules), the one entry the spec
 * allows. One request per test method.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac3bHandWritten303Test extends StorefrontTestCase
{
    use PriorityRules;

    /**
     * @dataProvider targets
     * @param string $kind
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('targets')]
    public function testAHandWritten303SendsToTheHomePageWhateverTheTarget(string $kind, bool $notFoundOnly): void
    {
        $data = [
            'request_path'   => $this->prefix . 'old',
            'redirect_type'  => 301,
            'not_found_only' => $notFoundOnly,
        ];
        if ($kind === 'cms') {
            $page = $this->cmsPage($this->prefix . 'page');
            $data += [
                'target_type'      => RedirectInterface::TARGET_TYPE_CMS_PAGE,
                'target_path'      => null,
                'target_entity_id' => (int) $page->getId(),
            ];
        } else {
            $data += ['target_path' => $this->prefix . 'elsewhere'];
        }
        $rule = $this->rule($data);
        $this->writeRedirectTypeDirectly((int) $rule->getRedirectId(), 303);

        $response = $this->send($this->prefix . 'old');

        $this->assertRedirectsTo($response, 303, $this->baseLinkUrl());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function targets(): array
    {
        return [
            'url, always-apply'     => ['url', false],
            'url, not-found-only'   => ['url', true],
            'cms page, always-apply' => ['cms', false],
        ];
    }

    /**
     * An automatic rule holding 303 is invalid: it doesn't redirect, so the 404 stands.
     *
     * @return void
     */
    public function testAnAutomaticRuleHolding303DoesNotRedirect(): void
    {
        $rule = $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'elsewhere',
            'not_found_only' => true,
            'source'         => RedirectInterface::SOURCE_AUTO,
        ]);
        $this->writeRedirectTypeDirectly((int) $rule->getRedirectId(), 303);

        $response = $this->send($this->prefix . 'old');

        $this->assertNotRedirected($response, 404);
    }
}

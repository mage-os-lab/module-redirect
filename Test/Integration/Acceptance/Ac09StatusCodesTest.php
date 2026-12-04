<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-9: status codes 301/302/307/308; 410 renders the no-route page content with 410 and
 * `no-store`.
 *
 * Both stages: the router answers always-apply rules, the not-found handler and the redirect
 * controller answer not-found-only rules.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac09StatusCodesTest extends StorefrontTestCase
{
    /**
     * @dataProvider redirects
     * @param int $status
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('redirects')]
    public function testARedirectIsSentWithItsStatusCode(int $status, bool $notFoundOnly): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'redirect_type'  => $status,
            'not_found_only' => $notFoundOnly,
        ]);

        $response = $this->send($this->prefix . 'old');

        $this->assertRedirectsTo($response, $status, $this->baseLinkUrl() . $this->prefix . 'new');
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function redirects(): array
    {
        $cases = [];
        foreach ([301, 302, 307, 308] as $status) {
            $cases[$status . ' always-apply']    = [$status, false];
            $cases[$status . ' not-found-only'] = [$status, true];
        }

        return $cases;
    }

    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testA410RendersTheNoRoutePageWith410AndNoStore(bool $notFoundOnly): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'gone',
            'target_path'    => null,
            'redirect_type'  => 410,
            'not_found_only' => $notFoundOnly,
        ]);

        $response = $this->send($this->prefix . 'gone');

        $this->assertNotRedirected($response, 410);
        $this->assertStringContainsString(
            $this->noRoutePageTitle($this->currentStoreId()),
            (string) $response->getBody(),
            'The body is the store view\'s no-route CMS page.'
        );
        $this->assertStringContainsString('no-store', $this->cacheControl($response));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\TestFramework\Helper\Bootstrap;
use Magento\Webapi\Model\Config as WebapiConfig;
use Magento\Webapi\Model\Config\Converter;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-13 and AC-37, the routes: every route of §6.7, with its method, the repository method
 * that serves it, and the one ACL resource it needs — as the merged webapi.xml gives them to the
 * REST router.
 *
 * The ID parameter is `:redirectId`, so that a PUT's path value lands in the body's redirect_id
 * (§5.3 F9); the by-path routes are exact, so `/redirects/by-path` is never taken for an ID.
 *
 * @magentoAppIsolation enabled
 */
class Ac13RestRoutesTest extends TestCase
{
    private const BASE = '/V1/mageos-redirect/redirects';

    /**
     * @dataProvider routes
     * @param string $url
     * @param string $method
     * @param string $serviceMethod
     * @param string $resource
     * @return void
     */
    #[DataProvider('routes')]
    public function testTheRouteIsServedByTheRepositoryBehindItsAclResource(
        string $url,
        string $method,
        string $serviceMethod,
        string $resource
    ): void {
        $routes = Bootstrap::getObjectManager()->get(WebapiConfig::class)->getServices()[Converter::KEY_ROUTES] ?? [];

        $this->assertArrayHasKey($url, $routes, 'No route ' . $url);
        $this->assertArrayHasKey($method, $routes[$url], 'No ' . $method . ' on ' . $url);
        $service = $routes[$url][$method][Converter::KEY_SERVICE];
        $this->assertSame(RedirectRepositoryInterface::class, $service[Converter::KEY_SERVICE_CLASS]);
        $this->assertSame($serviceMethod, $service[Converter::KEY_SERVICE_METHOD]);
        $route = $routes[$url][$method];
        $this->assertSame([$resource], array_keys($route[Converter::KEY_ACL_RESOURCES]), 'ACL resources.');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function routes(): array
    {
        $view   = 'MageOS_Redirect::redirect';
        $save   = 'MageOS_Redirect::redirect_save';
        $delete = 'MageOS_Redirect::redirect_delete';
        $byId   = self::BASE . '/:redirectId';
        $byPath = self::BASE . '/by-path';

        return [
            'GET list'       => [self::BASE, 'GET', 'getList', $view],
            'GET by ID'      => [$byId, 'GET', 'getById', $view],
            'POST'           => [self::BASE, 'POST', 'save', $save],
            'PUT by ID'      => [$byId, 'PUT', 'save', $save],
            'DELETE by ID'   => [$byId, 'DELETE', 'deleteById', $delete],
            'PUT by path'    => [$byPath, 'PUT', 'saveByPath', $save],
            'DELETE by path' => [$byPath, 'DELETE', 'deleteByPath', $delete],
        ];
    }

    /**
     * No other route serves the repository: every way in is one of the routes above, behind its ACL.
     *
     * @return void
     */
    public function testNoOtherRouteServesTheRepository(): void
    {
        $routes = Bootstrap::getObjectManager()->get(WebapiConfig::class)->getServices()[Converter::KEY_ROUTES] ?? [];
        $served = [];
        foreach ($routes as $url => $methods) {
            foreach ($methods as $method => $route) {
                $class = $route[Converter::KEY_SERVICE][Converter::KEY_SERVICE_CLASS];
                if ($class === RedirectRepositoryInterface::class) {
                    $served[] = $method . ' ' . $url;
                }
            }
        }
        sort($served);

        $expected = array_map(static fn (array $route): string => $route[1] . ' ' . $route[0], self::routes());
        sort($expected);
        $this->assertSame(array_values($expected), $served);
    }
}

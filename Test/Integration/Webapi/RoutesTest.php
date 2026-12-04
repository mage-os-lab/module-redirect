<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Webapi;

use Magento\Framework\Webapi\Rest\Request;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\Webapi\Controller\Rest\Router;
use Magento\Webapi\Model\Config;
use Magento\Webapi\Model\Config\Converter;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The REST routes of PLAN-I §6.7 as Magento merged them: each URL and method on its repository
 * method, behind its own ACL resource, so a token that may view rules can't save or delete them.
 *
 * @magentoAppArea webapi_rest
 */
class RoutesTest extends TestCase
{
    private const BASE = '/V1/mageos-redirect/redirects';

    /**
     * @dataProvider routes
     * @param string $url
     * @param string $httpMethod
     * @param string $serviceMethod
     * @param string $aclResource
     */
    #[DataProvider('routes')]
    public function testTheRouteCallsItsMethodBehindItsAclResource(
        string $url,
        string $httpMethod,
        string $serviceMethod,
        string $aclResource
    ): void {
        $routes = Bootstrap::getObjectManager()->get(Config::class)->getServices()[Converter::KEY_ROUTES];

        $this->assertArrayHasKey($url, $routes);
        $this->assertArrayHasKey($httpMethod, $routes[$url]);
        $route = $routes[$url][$httpMethod];
        $this->assertSame(
            [
                Converter::KEY_SERVICE_CLASS  => RedirectRepositoryInterface::class,
                Converter::KEY_SERVICE_METHOD => $serviceMethod,
            ],
            $route[Converter::KEY_SERVICE]
        );
        $this->assertSame([$aclResource], array_keys($route[Converter::KEY_ACL_RESOURCES]));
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
            'search'         => [self::BASE, 'GET', 'getList', $view],
            'read'           => [$byId, 'GET', 'getById', $view],
            'create'         => [self::BASE, 'POST', 'save', $save],
            'update'         => [$byId, 'PUT', 'save', $save],
            'delete'         => [$byId, 'DELETE', 'deleteById', $delete],
            'save by path'   => [$byPath, 'PUT', 'saveByPath', $save],
            'delete by path' => [$byPath, 'DELETE', 'deleteByPath', $delete],
        ];
    }

    public function testNoOtherRouteServesTheRepository(): void
    {
        $routes = Bootstrap::getObjectManager()->get(Config::class)->getServices()[Converter::KEY_ROUTES];
        $ours   = [];
        foreach ($routes as $url => $methods) {
            foreach ($methods as $httpMethod => $route) {
                $serviceClass = $route[Converter::KEY_SERVICE][Converter::KEY_SERVICE_CLASS];
                if ($serviceClass === RedirectRepositoryInterface::class) {
                    $ours[] = $httpMethod . ' ' . $url;
                }
            }
        }
        sort($ours);

        $this->assertCount(\count(self::routes()), $ours, implode("\n", $ours));
    }

    /**
     * "by-path" also fits /:redirectId. The exact route must answer, and no `redirectId` of
     * "by-path" may reach the request, where a PUT would copy it into the body's rule.
     *
     * @dataProvider byPathMethods
     * @param string $httpMethod
     * @param string $serviceMethod
     */
    #[DataProvider('byPathMethods')]
    public function testTheByPathUrlIsNotTakenForAnId(string $httpMethod, string $serviceMethod): void
    {
        $request = Bootstrap::getObjectManager()->create(Request::class);
        $request->setMethod($httpMethod);
        $request->setPathInfo(self::BASE . '/by-path');

        $route = Bootstrap::getObjectManager()->create(Router::class)->match($request);

        $this->assertSame($serviceMethod, $route->getServiceMethod());
        $this->assertArrayNotHasKey('redirectId', $request->getParams());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function byPathMethods(): array
    {
        return [
            'PUT'    => ['PUT', 'saveByPath'],
            'DELETE' => ['DELETE', 'deleteByPath'],
        ];
    }

    public function testAnIdInTheUrlReachesTheRequestAsRedirectId(): void
    {
        $request = Bootstrap::getObjectManager()->create(Request::class);
        $request->setMethod('PUT');
        $request->setPathInfo(self::BASE . '/42');

        $route = Bootstrap::getObjectManager()->create(Router::class)->match($request);

        $this->assertSame('save', $route->getServiceMethod());
        $this->assertSame('42', $request->getParam('redirectId'));
    }
}

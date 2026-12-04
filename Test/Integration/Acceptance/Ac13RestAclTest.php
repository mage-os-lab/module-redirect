<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Acl\Data\CacheInterface as AclDataCache;
use Magento\Framework\Authorization;
use Magento\Framework\Authorization\Policy\Acl as AclPolicy;
use Magento\Framework\Webapi\Authorization as WebapiAuthorization;
use Magento\Integration\Api\AuthorizationServiceInterface;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\Webapi\Model\Config as WebapiConfig;
use Magento\Webapi\Model\Config\Converter;
use Magento\Webapi\Model\WebapiRoleLocator;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-13 and AC-37, the ACL: a token with view-only ACL can't save or delete — on the ID
 * routes and on the by-path routes. (L: the same with a real view-only integration token over HTTP
 * is in the live script.)
 *
 * Core has no integration-level test of REST ACL; its own checks are API-functional. This builds
 * what a REST request is checked against, from real parts: an integration whose role is granted the
 * listed resources (core's AuthorizationService, as the admin's integration form does), core's ACL
 * policy, the webapi role locator that finds an integration's role from the token's user context,
 * and Webapi\Authorization — the check RequestValidator::checkPermissions() runs with each route's
 * ACL resources. The routes' resources come from the merged webapi.xml.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac13RestAclTest extends TestCase
{
    private const VIEW   = 'MageOS_Redirect::redirect';
    private const SAVE   = 'MageOS_Redirect::redirect_save';
    private const DELETE = 'MageOS_Redirect::redirect_delete';

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        // The roles were rolled back with the test's transaction; the ACL built from them must go too.
        Bootstrap::getObjectManager()->get(AclDataCache::class)->clean();
        Bootstrap::getObjectManager()->get(AclBuilder::class)->resetRuntimeAcl();
        parent::tearDown();
    }

    /**
     * @dataProvider grants
     * @param string[] $resources Granted to the integration
     * @param array<string, bool> $expected Route label => allowed
     * @return void
     */
    #[DataProvider('grants')]
    public function testEachRouteIsAllowedOnlyWithItsResource(array $resources, array $expected): void
    {
        $authorization = $this->authorizationFor($this->integrationGranted($resources));

        $actual = [];
        foreach ($this->routes() as $label => $routeResources) {
            $actual[$label] = $authorization->isAllowed($routeResources);
        }
        ksort($actual);
        ksort($expected);

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{0: string[], 1: array<string, bool>}>
     */
    public static function grants(): array
    {
        $routes = static fn (bool $read, bool $save, bool $delete): array => [
            'DELETE /V1/mageos-redirect/redirects/:redirectId' => $delete,
            'DELETE /V1/mageos-redirect/redirects/by-path'     => $delete,
            'GET /V1/mageos-redirect/redirects'                => $read,
            'GET /V1/mageos-redirect/redirects/:redirectId'    => $read,
            'POST /V1/mageos-redirect/redirects'               => $save,
            'PUT /V1/mageos-redirect/redirects/:redirectId'    => $save,
            'PUT /V1/mageos-redirect/redirects/by-path'        => $save,
        ];

        return [
            'view only'              => [[self::VIEW], $routes(true, false, false)],
            'view and save'          => [[self::VIEW, self::SAVE], $routes(true, true, false)],
            'view, save and delete'  => [[self::VIEW, self::SAVE, self::DELETE], $routes(true, true, true)],
            'nothing of this module' => [['Magento_Catalog::catalog'], $routes(false, false, false)],
        ];
    }

    /**
     * Every route serving the repository, as "METHOD url" => its ACL resources.
     *
     * @return array<string, string[]>
     */
    private function routes(): array
    {
        $routes = Bootstrap::getObjectManager()->get(WebapiConfig::class)->getServices()[Converter::KEY_ROUTES] ?? [];
        $ours   = [];
        foreach ($routes as $url => $methods) {
            foreach ($methods as $method => $route) {
                $class = $route[Converter::KEY_SERVICE][Converter::KEY_SERVICE_CLASS];
                if ($class === RedirectRepositoryInterface::class) {
                    $ours[$method . ' ' . $url] = array_keys($route[Converter::KEY_ACL_RESOURCES]);
                }
            }
        }

        return $ours;
    }

    /**
     * An integration whose role is granted exactly these resources.
     *
     * @param string[] $resources
     * @return int
     */
    private function integrationGranted(array $resources): int
    {
        $objectManager = Bootstrap::getObjectManager();
        $integration   = $objectManager->get(IntegrationServiceInterface::class)->create([
            'name'     => 'mageos-redirect-ac13-' . uniqid(),
            'resource' => $resources,
        ]);
        $integrationId = (int) $integration->getId();
        $objectManager->get(AuthorizationServiceInterface::class)->grantPermissions($integrationId, $resources);
        $objectManager->get(AclBuilder::class)->resetRuntimeAcl();

        return $integrationId;
    }

    /**
     * The REST permission check as a request with this integration's token gets it.
     *
     * @param int $integrationId
     * @return WebapiAuthorization
     */
    private function authorizationFor(int $integrationId): WebapiAuthorization
    {
        $objectManager = Bootstrap::getObjectManager();
        $userContext   = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserId')->willReturn($integrationId);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_INTEGRATION);

        $authorization = $objectManager->create(Authorization::class, [
            'aclPolicy'   => $objectManager->get(AclPolicy::class),
            'roleLocator' => $objectManager->create(WebapiRoleLocator::class, ['userContext' => $userContext]),
        ]);

        return $objectManager->create(WebapiAuthorization::class, ['authorization' => $authorization]);
    }
}

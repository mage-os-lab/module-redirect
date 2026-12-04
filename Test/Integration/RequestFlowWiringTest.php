<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration;

use Magento\Framework\App\Router\NoRouteHandler as CoreNoRouteHandler;
use Magento\Framework\App\Router\NoRouteHandlerList;
use Magento\Framework\App\RouterListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\UrlRewrite\Controller\Router as UrlRewriteRouter;
use MageOS\Redirect\Controller\Router;
use MageOS\Redirect\Router\NoRouteHandler;
use PHPUnit\Framework\TestCase;

/**
 * The two storefront hook points sit where PLAN-I §6.3 puts them, in the order Magento runs them.
 *
 * Always-apply rules must be checked before Magento's own URL rewrites, or a rule over a live
 * product URL never fires; not-found-only rules before core's 404 page, or they never fire at all.
 *
 * @magentoAppArea frontend
 */
class RequestFlowWiringTest extends TestCase
{
    /**
     * @return void
     */
    public function testTheRouterRunsBeforeUrlRewrites(): void
    {
        $order = $this->classesInOrder(Bootstrap::getObjectManager()->create(RouterListInterface::class));

        $this->assertContains(Router::class, $order);
        $this->assertContains(UrlRewriteRouter::class, $order);
        $this->assertLessThan(
            array_search(UrlRewriteRouter::class, $order, true),
            array_search(Router::class, $order, true)
        );
    }

    /**
     * @return void
     */
    public function testTheNotFoundHandlerRunsBeforeCoresDefault(): void
    {
        $handlers = Bootstrap::getObjectManager()->create(NoRouteHandlerList::class)->getHandlers();
        $order    = $this->classesInOrder($handlers);

        $this->assertContains(NoRouteHandler::class, $order);
        $this->assertContains(CoreNoRouteHandler::class, $order);
        $this->assertLessThan(
            array_search(CoreNoRouteHandler::class, $order, true),
            array_search(NoRouteHandler::class, $order, true)
        );
    }

    /**
     * The class of each object, in iteration order; interceptors are reported as their parent.
     *
     * @param iterable<object> $objects
     * @return string[]
     */
    private function classesInOrder(iterable $objects): array
    {
        $classes = [];
        foreach ($objects as $object) {
            $class     = \get_class($object);
            $classes[] = str_ends_with($class, '\\Interceptor') ? (string) get_parent_class($object) : $class;
        }

        return $classes;
    }
}

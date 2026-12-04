<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Router;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Http\RequestMatcher;
use MageOS\Redirect\Router\NoRouteHandler;
use PHPUnit\Framework\TestCase;

/**
 * The handler is registered in core's global handler list (PLAN-I §5.3), so the admin and every
 * other area run it too: it must claim storefront requests only.
 *
 * The matcher here answers every path, so the area is the only reason the handler can decline; the
 * storefront case shows it would otherwise claim.
 *
 * @magentoAppIsolation enabled
 */
class NoRouteHandlerAreaTest extends TestCase
{
    /**
     * @magentoAppArea frontend
     * @return void
     */
    public function testTheStorefrontIsClaimed(): void
    {
        $this->assertTrue($this->handler()->process($this->request()));
    }

    /**
     * @magentoAppArea adminhtml
     * @return void
     */
    public function testTheAdminIsNeverClaimed(): void
    {
        $this->assertFalse($this->handler()->process($this->request()));
    }

    /**
     * The global area: cron, the command line, queue consumers.
     *
     * @magentoAppArea global
     * @return void
     */
    public function testTheGlobalAreaIsNeverClaimed(): void
    {
        $this->assertFalse($this->handler()->process($this->request()));
    }

    /**
     * The handler as configured, asking a matcher that answers every path.
     *
     * @return NoRouteHandler
     */
    private function handler(): NoRouteHandler
    {
        $answer  = $this->createStub(MatchResultInterface::class);
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($answer);
        $objectManager = Bootstrap::getObjectManager();

        return $objectManager->create(NoRouteHandler::class, [
            'requestMatcher' => $objectManager->create(RequestMatcher::class, ['matcher' => $matcher]),
        ]);
    }

    /**
     * A GET for an unknown storefront path.
     *
     * @return HttpRequest
     */
    private function request(): HttpRequest
    {
        $request = Bootstrap::getObjectManager()->get(RequestInterface::class);
        $this->assertInstanceOf(HttpRequest::class, $request);
        $request->setMethod('GET');
        $request->setRequestUri('/mageos-redirect-b3-area-check');

        return $request;
    }
}

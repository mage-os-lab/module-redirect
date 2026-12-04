<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Router;

use Magento\Framework\App\Area;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\PathInfo;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Http\RequestMatcher;
use MageOS\Redirect\Router\NoRouteHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The handler sits in core's global handler list, so it must decline everything that isn't a
 * storefront 404 it answers — and must never claim a request twice, which loops the front
 * controller into a 500.
 */
class NoRouteHandlerTest extends TestCase
{
    public function testAMatchedStorefront404IsHeldAndRoutedToTheController(): void
    {
        $holder  = new MatchHolder();
        $answer  = $this->createStub(MatchResultInterface::class);
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('/old-product.html', 'colour=red', 4, RedirectMatcherInterface::STAGE_NOT_FOUND)
            ->willReturn($answer);
        $request = $this->createMock(HttpRequest::class);
        $this->configure($request, null);
        $request->expects($this->once())->method('setModuleName')->with('mageos-redirect');
        $request->expects($this->once())->method('setControllerName')->with('redirect');
        $request->expects($this->once())->method('setActionName')->with('index');

        $this->assertTrue($this->handler($matcher, $holder)->process($request));
        $this->assertSame($answer, $holder->take());
    }

    public function testARequestWithoutAnOriginalPathInfoIsAskedAboutAsTheHomePage(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('', '', 4, RedirectMatcherInterface::STAGE_NOT_FOUND)
            ->willReturn(null);
        $request = $this->createStub(HttpRequest::class);
        $request->method('isGet')->willReturn(true);
        $request->method('getRequestUri')->willReturn('');
        $request->method('getOriginalPathInfo')->willReturn(null);
        $request->method('getModuleName')->willReturn(null);

        $this->assertFalse($this->handler($matcher, new MatchHolder())->process($request));
    }

    public function testAnUnmatched404IsLeftToCoresHandler(): void
    {
        $holder  = new MatchHolder();
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn(null);

        $this->assertFalse($this->handler($matcher, $holder)->process($this->request(null)));
        $this->assertNull($holder->take());
    }

    /**
     * @dataProvider otherAreas
     * @param string|null $area Null: no area set
     */
    #[DataProvider('otherAreas')]
    public function testOutsideTheStorefrontNothingIsClaimedOrAsked(?string $area): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertFalse($this->handler($matcher, new MatchHolder(), $area)->process($this->request(null)));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function otherAreas(): array
    {
        return [
            'admin'       => [Area::AREA_ADMINHTML],
            'REST'        => [Area::AREA_WEBAPI_REST],
            'GraphQL'     => [Area::AREA_GRAPHQL],
            'cron'        => [Area::AREA_CRONTAB],
            'no area set' => [null],
        ];
    }

    public function testARequestAlreadyRoutedToTheControllerIsNeverClaimedAgain(): void
    {
        // The controller found nothing to serve (or was requested directly) and answered 404;
        // claiming the request again would send it back there for ever.
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertFalse($this->handler($matcher, new MatchHolder())->process($this->request('mageos-redirect')));
    }

    public function testANonHttpRequestIsDeclined(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertFalse(
            $this->handler($matcher, new MatchHolder())->process($this->createStub(RequestInterface::class))
        );
    }

    /**
     * @param RedirectMatcherInterface $matcher
     * @param MatchHolder $holder
     * @param string|null $area Null: no area set
     * @return NoRouteHandler
     */
    private function handler(
        RedirectMatcherInterface $matcher,
        MatchHolder $holder,
        ?string $area = Area::AREA_FRONTEND
    ): NoRouteHandler {
        $state = $this->createStub(State::class);
        if ($area === null) {
            $state->method('getAreaCode')->willThrowException(new LocalizedException(__('Area code is not set')));
        } else {
            $state->method('getAreaCode')->willReturn($area);
        }
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn('4');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new NoRouteHandler(
            $state,
            new RequestMatcher(
                $matcher,
                $storeManager,
                new PathInfo(),
                $holder,
                $this->createStub(HitRecorderInterface::class)
            )
        );
    }

    /**
     * A GET request for /old-product.html?colour=red that has 404ed.
     *
     * @param string|null $moduleName
     * @return HttpRequest
     */
    private function request(?string $moduleName): HttpRequest
    {
        $request = $this->createStub(HttpRequest::class);
        $this->configure($request, $moduleName);

        return $request;
    }

    /**
     * @param HttpRequest&\PHPUnit\Framework\MockObject\Stub $request
     * @param string|null $moduleName
     * @return void
     */
    private function configure(HttpRequest $request, ?string $moduleName): void
    {
        $request->method('isGet')->willReturn(true);
        $request->method('getRequestUri')->willReturn('/old-product.html?colour=red');
        // By the time a disabled product 404s, its path info is the rewrite's internal target; the
        // handler matches the path the visitor asked for.
        $request->method('getPathInfo')->willReturn('/catalog/product/view/id/5');
        $request->method('getOriginalPathInfo')->willReturn('/old-product.html');
        $request->method('getModuleName')->willReturn($moduleName);
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller;

use Magento\Framework\App\Action\Redirect;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\PathInfo;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Controller\Router;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Http\RequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The router answers always-apply rules on the first routing pass only: the front controller runs
 * every router again after each forward, and a second lookup would cost a query for nothing.
 */
class RouterTest extends TestCase
{
    private const STORE_ID = 2;

    public function testARedirectIsSentOnTheResponseAndCountedOnce(): void
    {
        $response = $this->createMock(HttpResponse::class);
        $response->expects($this->once())->method('setRedirect')->with('https://example.test/new', 308);
        $request = $this->mockRequest();
        $request->expects($this->once())->method('setDispatched')->with(true);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(9, self::STORE_ID);
        $redirectAction = $this->createStub(Redirect::class);

        $action = $this->router(
            $this->matcherAnswering($this->answer(308, 'https://example.test/new')),
            $response,
            $recorder,
            [Redirect::class => $redirectAction]
        )->match($request);

        $this->assertSame($redirectAction, $action);
    }

    public function testA410IsHandedToTheControllerWhichCountsIt(): void
    {
        $holder   = new MatchHolder();
        $answer   = $this->answer(410, null);
        $response = $this->createMock(HttpResponse::class);
        $response->expects($this->never())->method('setRedirect');
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');
        $request = $this->mockRequest();
        $request->expects($this->never())->method('setDispatched');
        $request->expects($this->once())->method('setModuleName')->with(Index::FRONT_NAME);
        $controller = $this->createStub(Index::class);

        $action = $this->router(
            $this->matcherAnswering($answer),
            $response,
            $recorder,
            [Index::class => $controller],
            $holder
        )->match($request);

        $this->assertSame($controller, $action, 'Returned directly, so no later router can take the request.');
        $this->assertSame($answer, $holder->take());
    }

    public function testNoAnswerLeavesTheRequestToTheNextRouters(): void
    {
        $response = $this->createMock(HttpResponse::class);
        $response->expects($this->never())->method('setRedirect');

        $this->assertNull($this->router($this->matcherAnswering(null), $response)->match($this->request()));
    }

    /**
     * @dataProvider laterPasses
     * @param string|null $moduleName
     * @param mixed[] $beforeForward
     * @param string $pathInfo
     */
    #[DataProvider('laterPasses')]
    public function testARoutedOrForwardedRequestIsNeverAskedAbout(
        ?string $moduleName,
        array $beforeForward,
        string $pathInfo
    ): void {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertNull(
            $this->router($matcher)->match($this->request($moduleName, $beforeForward, $pathInfo))
        );
    }

    /**
     * @return array<string, array{0: string|null, 1: mixed[], 2: string}>
     */
    public static function laterPasses(): array
    {
        return [
            'a router named the module'      => ['cms', [], '/old-page'],
            'forwarded to noroute'           => [null, ['module_name' => 'catalog'], '/old-page'],
            'a URL rewrite replaced the path' => [null, [], '/catalog/product/view/id/5'],
        ];
    }

    public function testTheVisitorsPathIsAskedAboutAtTheAlwaysStage(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('/old-page', '', self::STORE_ID, RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn(null);

        $this->router($matcher)->match($this->request());
    }

    public function testARequestWithoutAPathInfoIsAskedAboutAsTheHomePage(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('', '', self::STORE_ID, RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn(null);
        $request = $this->createStub(HttpRequest::class);
        $request->method('isGet')->willReturn(true);
        $request->method('getRequestUri')->willReturn('');
        $request->method('getBeforeForwardInfo')->willReturn([]);
        $request->method('getPathInfo')->willReturn(null);

        $this->router($matcher)->match($request);
    }

    public function testANonHttpRequestIsLeftAlone(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertNull($this->router($matcher)->match($this->createStub(RequestInterface::class)));
    }

    /**
     * @param RedirectMatcherInterface $matcher
     * @param HttpResponse|null $response
     * @param HitRecorderInterface|null $recorder
     * @param array<string, object> $actions Class => the action ActionFactory creates
     * @param MatchHolder|null $holder
     * @return Router
     */
    private function router(
        RedirectMatcherInterface $matcher,
        ?HttpResponse $response = null,
        ?HitRecorderInterface $recorder = null,
        array $actions = [],
        ?MatchHolder $holder = null
    ): Router {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn((string) self::STORE_ID);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $actionFactory = $this->createStub(ActionFactory::class);
        $actionFactory->method('create')->willReturnCallback(
            static fn (string $class): ?object => $actions[$class] ?? null
        );

        return new Router(
            new RequestMatcher(
                $matcher,
                $storeManager,
                new PathInfo(),
                $holder ?? new MatchHolder(),
                $recorder ?? $this->createStub(HitRecorderInterface::class)
            ),
            $actionFactory,
            $response ?? $this->createStub(HttpResponse::class)
        );
    }

    /**
     * A GET request for /old-page on its first routing pass, for a test that sets expectations on it.
     *
     * @return HttpRequest&MockObject
     */
    private function mockRequest(): HttpRequest
    {
        $request = $this->createMock(HttpRequest::class);
        $this->configureRequest($request, null, [], '/old-page');

        return $request;
    }

    /**
     * A GET request for /old-page, on the routing pass described.
     *
     * @param string|null $moduleName
     * @param mixed[] $beforeForward
     * @param string $pathInfo
     * @return HttpRequest
     */
    private function request(
        ?string $moduleName = null,
        array $beforeForward = [],
        string $pathInfo = '/old-page'
    ): HttpRequest {
        $request = $this->createStub(HttpRequest::class);
        $this->configureRequest($request, $moduleName, $beforeForward, $pathInfo);

        return $request;
    }

    /**
     * @param HttpRequest&Stub $request
     * @param string|null $moduleName
     * @param mixed[] $beforeForward
     * @param string $pathInfo
     * @return void
     */
    private function configureRequest(
        HttpRequest $request,
        ?string $moduleName,
        array $beforeForward,
        string $pathInfo
    ): void {
        $request->method('isGet')->willReturn(true);
        $request->method('getRequestUri')->willReturn('/old-page');
        $request->method('getModuleName')->willReturn($moduleName);
        $request->method('getBeforeForwardInfo')->willReturn($beforeForward);
        $request->method('getPathInfo')->willReturn($pathInfo);
        $request->method('getOriginalPathInfo')->willReturn('/old-page');
    }

    /**
     * @param MatchResultInterface|null $answer
     * @return RedirectMatcherInterface
     */
    private function matcherAnswering(?MatchResultInterface $answer): RedirectMatcherInterface
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($answer);

        return $matcher;
    }

    /**
     * @param int $status
     * @param string|null $location
     * @return MatchResultInterface
     */
    private function answer(int $status, ?string $location): MatchResultInterface
    {
        $answer = $this->createStub(MatchResultInterface::class);
        $answer->method('getStatusCode')->willReturn($status);
        $answer->method('getLocation')->willReturn($location);
        $answer->method('getRedirectId')->willReturn(9);

        return $answer;
    }
}

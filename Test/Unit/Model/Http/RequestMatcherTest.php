<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Http;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\PathInfo;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Http\RequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The router, the not-found handler and the redirect controller share these rules; a slip here
 * redirects a form post, matches the wrong store view, or sends a redirect without a location.
 */
class RequestMatcherTest extends TestCase
{
    private const STORE_ID = 3;

    /**
     * @dataProvider askedMethods
     * @param bool $isGet
     * @param bool $isHead
     */
    #[DataProvider('askedMethods')]
    public function testGetAndHeadAreAskedWithThePathQueryAndStoreView(bool $isGet, bool $isHead): void
    {
        $answer  = $this->createStub(MatchResultInterface::class);
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('/old-page', 'b=2&a=1', self::STORE_ID, RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn($answer);

        $result = $this->requestMatcher($matcher)->match(
            $this->request($isGet, $isHead, '/default/old-page?b=2&a=1'),
            '/old-page',
            RedirectMatcherInterface::STAGE_ALWAYS
        );

        $this->assertSame($answer, $result);
    }

    /**
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function askedMethods(): array
    {
        return [
            'GET'  => [true, false],
            'HEAD' => [false, true],
        ];
    }

    public function testOtherMethodsAreNeverAsked(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $this->assertNull($this->requestMatcher($matcher)->match(
            $this->request(false, false, '/old-page'),
            '/old-page',
            RedirectMatcherInterface::STAGE_NOT_FOUND
        ));
    }

    public function testARequestWithoutAQueryAsksWithAnEmptyOne(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('/old-page', '', self::STORE_ID, RedirectMatcherInterface::STAGE_NOT_FOUND)
            ->willReturn(null);

        $this->assertNull($this->requestMatcher($matcher)->match(
            $this->request(true, false, '/old-page'),
            '/old-page',
            RedirectMatcherInterface::STAGE_NOT_FOUND
        ));
    }

    public function testTheAnswerIsHeldAndTheRequestRoutedToTheController(): void
    {
        $holder  = new MatchHolder();
        $answer  = $this->createStub(MatchResultInterface::class);
        $request = $this->createMock(HttpRequest::class);
        $request->expects($this->once())->method('setRouteName')->with('mageos_redirect');
        $request->expects($this->once())->method('setModuleName')->with('mageos-redirect');
        $request->expects($this->once())->method('setControllerName')->with('redirect');
        $request->expects($this->once())->method('setActionName')->with('index');
        $request->expects($this->once())->method('setControllerModule')->with('MageOS_Redirect');

        $this->requestMatcher($this->createStub(RedirectMatcherInterface::class), $holder)
            ->routeToAnswer($request, $answer);

        $this->assertSame($answer, $holder->take());
    }

    /**
     * @dataProvider moduleNames
     * @param string|null $moduleName
     * @param bool $expected
     */
    #[DataProvider('moduleNames')]
    public function testOnlyARequestNamingTheControllersModuleIsRoutedToIt(?string $moduleName, bool $expected): void
    {
        $request = $this->createStub(HttpRequest::class);
        $request->method('getModuleName')->willReturn($moduleName);

        $this->assertSame(
            $expected,
            $this->requestMatcher($this->createStub(RedirectMatcherInterface::class))->isRoutedToAnswer($request)
        );
    }

    /**
     * @return array<string, array{0: string|null, 1: bool}>
     */
    public static function moduleNames(): array
    {
        return [
            'routed here'      => ['mageos-redirect', true],
            'not routed yet'   => [null, false],
            'routed elsewhere' => ['cms', false],
        ];
    }

    /**
     * @dataProvider redirectStatuses
     * @param int $status
     */
    #[DataProvider('redirectStatuses')]
    public function testARedirectAnswerGivesItsLocation(int $status): void
    {
        $this->assertSame(
            'https://example.test/new',
            $this->requestMatcher($this->createStub(RedirectMatcherInterface::class))
                ->redirectLocation($this->answer($status, 'https://example.test/new', 7))
        );
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectStatuses(): array
    {
        return [
            '301 moved'               => [301],
            '302 found'               => [302],
            '303 see other (by hand)' => [303],
            '307 temporary'           => [307],
            '308 permanent'           => [308],
        ];
    }

    /**
     * @dataProvider brokenAnswers
     * @param int $status
     * @param string|null $location
     */
    #[DataProvider('brokenAnswers')]
    public function testAnAnswerThatIsNoRedirectFailsLoudly(int $status, ?string $location): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('rule 7 was answered with status ' . $status);

        $this->requestMatcher($this->createStub(RedirectMatcherInterface::class))
            ->redirectLocation($this->answer($status, $location, 7));
    }

    /**
     * @return array<string, array{0: int, 1: string|null}>
     */
    public static function brokenAnswers(): array
    {
        return [
            'redirect without a location'     => [301, null],
            'redirect with an empty location' => [308, ''],
            '410 is not a redirect'           => [410, null],
            'an unknown status'               => [200, 'https://example.test/new'],
        ];
    }

    /**
     * @dataProvider exactFailureMessages
     * @param int $status
     * @param string|null $location
     * @param string $message
     */
    #[DataProvider('exactFailureMessages')]
    public function testTheFailureMessageSaysWhatWasWrongWithTheAnswer(
        int $status,
        ?string $location,
        string $message
    ): void {
        try {
            $this->requestMatcher($this->createStub(RedirectMatcherInterface::class))
                ->redirectLocation($this->answer($status, $location, 7));
            $this->fail('A broken answer must throw.');
        } catch (\LogicException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: int, 1: string|null, 2: string}>
     */
    public static function exactFailureMessages(): array
    {
        return [
            'no location' => [
                301,
                null,
                'MageOS_Redirect: rule 7 was answered with status 301 and no location; a redirect needs 301, 302, '
                . '303, 307 or 308 and a location.',
            ],
            'a location, wrong status' => [
                200,
                'https://example.test/new',
                'MageOS_Redirect: rule 7 was answered with status 200 and a location; a redirect needs 301, 302, '
                . '303, 307 or 308 and a location.',
            ],
        ];
    }

    public function testAMissingRequestUriIsAnEmptyQuery(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('match')
            ->with('/old-page', '', self::STORE_ID, RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn(null);
        $request = $this->createStub(HttpRequest::class);
        $request->method('isGet')->willReturn(true);
        $request->method('getRequestUri')->willReturn(null);

        $this->requestMatcher($matcher)->match($request, '/old-page', RedirectMatcherInterface::STAGE_ALWAYS);
    }

    public function testAServedRuleIsCountedInTheServingStoreView(): void
    {
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(7, self::STORE_ID);

        $this->requestMatcher($this->createStub(RedirectMatcherInterface::class), null, $recorder)
            ->countServed($this->answer(301, 'https://example.test/new', 7));
    }

    public function testAnAnswerWithoutARuleIsNotCounted(): void
    {
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $this->requestMatcher($this->createStub(RedirectMatcherInterface::class), null, $recorder)
            ->countServed($this->answer(301, 'https://example.test/category.html', null));
    }

    /**
     * @param RedirectMatcherInterface $matcher
     * @param MatchHolder|null $holder
     * @param HitRecorderInterface|null $recorder
     * @return RequestMatcher
     */
    private function requestMatcher(
        RedirectMatcherInterface $matcher,
        ?MatchHolder $holder = null,
        ?HitRecorderInterface $recorder = null
    ): RequestMatcher {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn((string) self::STORE_ID);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new RequestMatcher(
            $matcher,
            $storeManager,
            new PathInfo(),
            $holder ?? new MatchHolder(),
            $recorder ?? $this->createStub(HitRecorderInterface::class)
        );
    }

    /**
     * @param bool $isGet
     * @param bool $isHead
     * @param string $requestUri
     * @return HttpRequest
     */
    private function request(bool $isGet, bool $isHead, string $requestUri): HttpRequest
    {
        $request = $this->createStub(HttpRequest::class);
        $request->method('isGet')->willReturn($isGet);
        $request->method('isHead')->willReturn($isHead);
        $request->method('getRequestUri')->willReturn($requestUri);

        return $request;
    }

    /**
     * @param int $status
     * @param string|null $location
     * @param int|null $redirectId
     * @return MatchResultInterface
     */
    private function answer(int $status, ?string $location, ?int $redirectId): MatchResultInterface
    {
        $answer = $this->createStub(MatchResultInterface::class);
        $answer->method('getStatusCode')->willReturn($status);
        $answer->method('getLocation')->willReturn($location);
        $answer->method('getRedirectId')->willReturn($redirectId);

        return $answer;
    }
}

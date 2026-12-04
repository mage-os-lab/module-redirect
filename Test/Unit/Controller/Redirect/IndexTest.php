<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Controller\Redirect;

use Magento\Cms\Helper\Page as PageHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\PathInfo;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Http\RequestMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The controller serves only what the hook points held for this request: with nothing held it is a
 * plain 404, so its URL can never be used to redirect a visitor anywhere.
 */
class IndexTest extends TestCase
{
    private const STORE_ID = 5;

    public function testWithNothingHeldTheAnswerIs404AndNothingIsCounted(): void
    {
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');
        $redirects = $this->createMock(RedirectFactory::class);
        $redirects->expects($this->never())->method('create');

        $this->expectException(NotFoundException::class);

        $this->controller(new MatchHolder(), $recorder, $redirects)->execute();
    }

    /**
     * @dataProvider redirectStatuses
     * @param int $status
     */
    #[DataProvider('redirectStatuses')]
    public function testAHeldRedirectIsSentWithItsStatusAndCountedOnce(int $status): void
    {
        $redirect = $this->createMock(Redirect::class);
        $redirect->expects($this->once())->method('setUrl')->with('https://example.test/new')->willReturnSelf();
        $redirect->expects($this->once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(12, self::STORE_ID);

        $result = $this->controller(
            $this->holding($status, 'https://example.test/new', 12),
            $recorder,
            $redirects
        )->execute();

        $this->assertSame($redirect, $result);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectStatuses(): array
    {
        return [
            '301 moved'     => [301],
            '302 found'     => [302],
            '307 temporary' => [307],
            '308 permanent' => [308],
        ];
    }

    public function testTheAnswerIsServedOnceAndThenTheControllerIsA404(): void
    {
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setUrl')->willReturnSelf();
        $redirect->method('setHttpResponseCode')->willReturnSelf();
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);
        $controller = $this->controller(
            $this->holding(301, 'https://example.test/new', 12),
            $this->createStub(HitRecorderInterface::class),
            $redirects
        );
        $controller->execute();

        $this->expectException(NotFoundException::class);

        $controller->execute();
    }

    public function testAnAutomaticRedirectWithoutARuleIsServedButNotCounted(): void
    {
        $redirect = $this->createStub(Redirect::class);
        $redirect->method('setUrl')->willReturnSelf();
        $redirect->method('setHttpResponseCode')->willReturnSelf();
        $redirects = $this->createStub(RedirectFactory::class);
        $redirects->method('create')->willReturn($redirect);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $this->assertSame($redirect, $this->controller(
            $this->holding(301, 'https://example.test/category.html', null),
            $recorder,
            $redirects
        )->execute());
    }

    public function testARedirectWithoutALocationFailsLoudly(): void
    {
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $this->expectException(\LogicException::class);

        $this->controller($this->holding(301, null, 12), $recorder)->execute();
    }

    public function testA410IsTheStoresNotFoundPageWithStatus410AndNoStoreAndIsCounted(): void
    {
        $page = $this->createMock(Page::class);
        $page->expects($this->once())->method('setStatusHeader')->with(410, '1.1', 'Gone')->willReturnSelf();
        $headers = [];
        $page->method('setHeader')->willReturnCallback(
            function (string $name, string $value, bool $replace = false) use (&$headers, $page): Page {
                $headers[$name] = [$value, $replace];
                return $page;
            }
        );
        $page->expects($this->never())->method('addHandle');
        $helper = $this->createMock(PageHelper::class);
        $helper->expects($this->once())
            ->method('prepareResultPage')
            ->with($this->isInstanceOf(Index::class), 'no-route|2')
            ->willReturn($page);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(12, self::STORE_ID);

        $result = $this->controller($this->holding(410, null, 12), $recorder, null, $helper)->execute();

        $this->assertSame($page, $result);
        $this->assertSame(['410 Gone', false], $headers['Status'] ?? null);
        $this->assertSame([Index::NO_STORE, true], $headers['Cache-Control'] ?? null);
    }

    public function testWithoutAUsableNotFoundPageA410UsesCoresDefaultNotFoundText(): void
    {
        $fallback = $this->createMock(Page::class);
        $fallback->expects($this->once())->method('addHandle')->with('cms_index_defaultnoroute')->willReturnSelf();
        $fallback->expects($this->once())->method('setStatusHeader')->with(410, '1.1', 'Gone')->willReturnSelf();
        $fallback->method('setHeader')->willReturnSelf();
        $pages = $this->createStub(PageFactory::class);
        $pages->method('create')->willReturn($fallback);
        $helper = $this->createStub(PageHelper::class);
        $helper->method('prepareResultPage')->willReturn(false);

        $result = $this->controller(
            $this->holding(410, null, 12),
            $this->createStub(HitRecorderInterface::class),
            null,
            $helper,
            $pages
        )->execute();

        $this->assertSame($fallback, $result);
    }

    /**
     * @param MatchHolder $holder
     * @param HitRecorderInterface $recorder
     * @param RedirectFactory|null $redirects
     * @param PageHelper|null $helper
     * @param PageFactory|null $pages
     * @return Index
     */
    private function controller(
        MatchHolder $holder,
        HitRecorderInterface $recorder,
        ?RedirectFactory $redirects = null,
        ?PageHelper $helper = null,
        ?PageFactory $pages = null
    ): Index {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn((string) self::STORE_ID);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path, string $scope): ?string
                => $path === PageHelper::XML_PATH_NO_ROUTE_PAGE && $scope === ScopeInterface::SCOPE_STORE
                    ? 'no-route|2'
                    : null
        );

        return new Index(
            $holder,
            new RequestMatcher(
                $this->createStub(RedirectMatcherInterface::class),
                $storeManager,
                new PathInfo(),
                $holder,
                $recorder
            ),
            $redirects ?? $this->createStub(RedirectFactory::class),
            $pages ?? $this->createStub(PageFactory::class),
            $helper ?? $this->createStub(PageHelper::class),
            $scopeConfig
        );
    }

    /**
     * A holder with one answer in it.
     *
     * @param int $status
     * @param string|null $location
     * @param int|null $redirectId
     * @return MatchHolder
     */
    private function holding(int $status, ?string $location, ?int $redirectId): MatchHolder
    {
        $answer = $this->createStub(MatchResultInterface::class);
        $answer->method('getStatusCode')->willReturn($status);
        $answer->method('getLocation')->willReturn($location);
        $answer->method('getRedirectId')->willReturn($redirectId);
        $holder = new MatchHolder();
        $holder->hold($answer);

        return $holder;
    }
}

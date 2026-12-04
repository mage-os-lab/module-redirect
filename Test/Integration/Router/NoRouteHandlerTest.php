<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Router;

use Magento\Cms\Api\GetPageByIdentifierInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\TestFramework\TestCase\AbstractController;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Test\Integration\Model\Http\SavesRules;

/**
 * Not-found-only rules answer storefront 404s through the not-found handler and the answer
 * controller, and everything they don't answer is core's 404 — never a 500 from the front
 * controller looping (PLAN-I §5.3).
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation disabled
 */
class NoRouteHandlerTest extends AbstractController
{
    use SavesRules;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteSavedRules();
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testANotFoundOnlyRuleRedirectsAnUnknownPathThroughTheHandler(): void
    {
        $this->saveRule('mageos-redirect-b3-gone-page', 301, true, 'mageos-redirect-b3-landing');

        $this->dispatch('/mageos-redirect-b3-gone-page');

        $this->assertSame(301, $this->response()->getHttpResponseCode());
        $location = $this->response()->getHeader('Location');
        $this->assertNotFalse($location);
        $this->assertStringEndsWith('/mageos-redirect-b3-landing', $location->getFieldValue());
        $this->assertSame(Index::FRONT_NAME, $this->request()->getModuleName(), 'Not served by the handler.');
    }

    /**
     * A 410 is the store's not-found page with status 410, never stored by a cache.
     *
     * @return void
     */
    public function testANotFoundOnly410IsTheNotFoundPageWithStatus410AndNoStore(): void
    {
        $this->saveRule('mageos-redirect-b3-retired', 410, true, null);

        $this->dispatch('/mageos-redirect-b3-retired');

        $this->assertSame(410, $this->response()->getHttpResponseCode());
        $cacheControl = $this->response()->getHeader('Cache-Control');
        $this->assertNotFalse($cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl->getFieldValue());
        $this->assertFalse($this->response()->getHeader('Location'));
        $this->assertStringContainsString($this->notFoundPageTitle(), (string) $this->response()->getBody());
    }

    /**
     * With no rule, an unknown path is core's 404, served by core's own handler.
     *
     * @return void
     */
    public function testAnUnknownPathWithoutARuleIsCores404(): void
    {
        $this->dispatch('/mageos-redirect-b3-no-such-page');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertCoreServedTheNotFoundPage();
    }

    /**
     * The answer controller requested directly holds nothing to serve: a plain 404, never a 500.
     *
     * @return void
     */
    public function testRequestingTheAnswerControllerDirectlyIsAPlain404(): void
    {
        $this->dispatch('/mageos-redirect/redirect/index');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertCoreServedTheNotFoundPage();
    }

    /**
     * Even with a rule answering every 404, a direct request is not handed back to the handler: the
     * controller's own 404 is core's, so its URL can't be made to redirect, and the request can't
     * loop between the handler and the controller.
     *
     * @return void
     */
    public function testRequestingTheAnswerControllerDirectlyIsAPlain404EvenWhenEvery404Redirects(): void
    {
        $this->saveRule('*', 301, true, 'mageos-redirect-b3-landing');

        $this->dispatch('/mageos-redirect/redirect/index');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertFalse($this->response()->getHeader('Location'), 'The controller URL was redirected.');
        $this->assertCoreServedTheNotFoundPage();
    }

    /**
     * Core's handler routed the request to its not-found page, and that page was served.
     *
     * @return void
     */
    private function assertCoreServedTheNotFoundPage(): void
    {
        $this->assertSame('cms', $this->request()->getModuleName());
        $this->assertSame('noroute', $this->request()->getControllerName());
        $this->assertStringContainsString($this->notFoundPageTitle(), (string) $this->response()->getBody());
    }

    /**
     * The title of the store's not-found CMS page, as installed.
     *
     * @return string
     */
    private function notFoundPageTitle(): string
    {
        $page = $this->_objectManager->get(GetPageByIdentifierInterface::class)->execute('no-route', 0);

        return (string) $page->getTitle();
    }

    /**
     * @return HttpRequest
     */
    private function request(): HttpRequest
    {
        $request = $this->getRequest();
        $this->assertInstanceOf(HttpRequest::class, $request);

        return $request;
    }

    /**
     * @return HttpResponse
     */
    private function response(): HttpResponse
    {
        $response = $this->getResponse();
        $this->assertInstanceOf(HttpResponse::class, $response);

        return $response;
    }
}

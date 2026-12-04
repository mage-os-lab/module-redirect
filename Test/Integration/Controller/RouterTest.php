<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Controller;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\TestFramework\TestCase\AbstractController;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Test\Integration\Model\Http\SavesRules;

/**
 * The router answers always-apply rules for GET and HEAD, through the real front controller, and
 * leaves every other method to Magento.
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation disabled
 */
class RouterTest extends AbstractController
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
    public function testAGetIsRedirectedByAnAlwaysApplyRule(): void
    {
        $this->saveRule('mageos-redirect-b3-old', 301, false, 'mageos-redirect-b3-new');

        $this->dispatch('/mageos-redirect-b3-old');

        $this->assertRedirectedTo('mageos-redirect-b3-new', 301);
    }

    /**
     * @return void
     */
    public function testAHeadIsRedirectedTheSameWay(): void
    {
        $this->saveRule('mageos-redirect-b3-old', 308, false, 'mageos-redirect-b3-new');
        $this->request()->setMethod('HEAD');

        $this->dispatch('/mageos-redirect-b3-old');

        $this->assertRedirectedTo('mageos-redirect-b3-new', 308);
    }

    /**
     * A redirected POST would lose the submitted form, so the rule doesn't apply and Magento answers
     * as it would without the module: the path is unknown, so 404.
     *
     * @return void
     */
    public function testAPostPassesThroughUntouched(): void
    {
        $this->saveRule('mageos-redirect-b3-old', 301, false, 'mageos-redirect-b3-new');
        $this->request()->setMethod('POST');

        $this->dispatch('/mageos-redirect-b3-old');

        $this->assertSame(404, $this->response()->getHttpResponseCode());
        $this->assertFalse($this->response()->getHeader('Location'), 'A POST was redirected.');
    }

    /**
     * An always-apply 410 is served by the answer controller, as the store's not-found page.
     *
     * @return void
     */
    public function testAnAlwaysApply410IsTheNotFoundPageWithStatus410(): void
    {
        $this->saveRule('mageos-redirect-b3-gone', 410, false, null);

        $this->dispatch('/mageos-redirect-b3-gone');

        $this->assertSame(410, $this->response()->getHttpResponseCode());
        $this->assertSame(Index::FRONT_NAME, $this->request()->getModuleName());
        $cacheControl = $this->response()->getHeader('Cache-Control');
        $this->assertNotFalse($cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl->getFieldValue());
        $this->assertFalse($this->response()->getHeader('Location'));
    }

    /**
     * Assert a redirect with the status, to a location ending in the path.
     *
     * @param string $path
     * @param int $status
     * @return void
     */
    private function assertRedirectedTo(string $path, int $status): void
    {
        $this->assertSame($status, $this->response()->getHttpResponseCode());
        $location = $this->response()->getHeader('Location');
        $this->assertNotFalse($location, 'No Location header was sent.');
        $this->assertStringEndsWith('/' . $path, $location->getFieldValue());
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

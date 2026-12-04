<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Redirect;

use Magento\Cms\Helper\Page as PageHelper;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\ScopeInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Http\RequestMatcher;

/**
 * Serves an answer the storefront's hook points matched: a redirect, or the not-found page with 410.
 *
 * Reached only internally. The not-found handler routes a matched 404 here, and the router routes
 * an always-apply 410 here; both leave the answer in Model\Http\MatchHolder. The controller reads
 * that holder and nothing else — never a target from the request, which would make it an open
 * redirect. Requested directly, the holder is empty and the answer is core's plain 404.
 *
 * HEAD requests reach it too: core's GET action interface extends the HEAD one.
 */
class Index implements HttpGetActionInterface
{
    /**
     * The storefront route (etc/frontend/routes.xml) and the action the hook points route to.
     */
    public const ROUTE_ID   = 'mageos_redirect';
    public const FRONT_NAME = 'mageos-redirect';
    public const CONTROLLER = 'redirect';
    public const ACTION     = 'index';
    public const MODULE     = 'MageOS_Redirect';

    /**
     * What core's not-found page sends (Cms\Controller\Noroute\Index), so a 410 is never stored by
     * the page cache, a proxy or the browser.
     */
    public const NO_STORE = 'no-store, no-cache, must-revalidate, max-age=0';

    /**
     * Core's text for a store with no usable not-found CMS page (Cms\Controller\Index\DefaultNoRoute).
     */
    private const DEFAULT_NO_ROUTE_HANDLE = 'cms_index_defaultnoroute';

    /**
     * @param MatchHolder $matchHolder
     * @param RequestMatcher $requestMatcher
     * @param RedirectFactory $redirectFactory
     * @param PageFactory $pageFactory
     * @param PageHelper $pageHelper
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly MatchHolder $matchHolder,
        private readonly RequestMatcher $requestMatcher,
        private readonly RedirectFactory $redirectFactory,
        private readonly PageFactory $pageFactory,
        private readonly PageHelper $pageHelper,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Serve the held answer, counting it once; with nothing held, answer 404.
     *
     * The 404 is core's: the front controller forwards to `noroute`, the not-found handler declines
     * a request that has already been here (Router\NoRouteHandler), and core's handler serves the
     * not-found page.
     *
     * @throws NotFoundException Nothing was matched for this request
     * @throws \LogicException The matcher answered a redirect without a location, or an unknown status
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $result = $this->matchHolder->take();
        if ($result === null) {
            throw new NotFoundException(__('Page not found.'));
        }

        $response = $result->getStatusCode() === 410 ? $this->gone() : $this->redirect($result);
        $this->requestMatcher->countServed($result);

        return $response;
    }

    /**
     * A redirect to the answer's location, which the matcher has already checked and made absolute.
     *
     * @param MatchResultInterface $result
     * @return ResultInterface
     */
    private function redirect(MatchResultInterface $result): ResultInterface
    {
        $location = $this->requestMatcher->redirectLocation($result);

        return $this->redirectFactory->create()->setUrl($location)->setHttpResponseCode($result->getStatusCode());
    }

    /**
     * The store's not-found CMS page, as core renders it, with status 410.
     *
     * Core's own fallback applies when that page is missing or disabled: its default not-found text
     * (Cms\Controller\Noroute\Index forwards to Cms\Controller\Index\DefaultNoRoute for it).
     *
     * @return Page
     */
    private function gone(): Page
    {
        // Read and passed exactly as core's not-found page does: the stored value may carry a `|id`
        // suffix, which prepareResultPage() strips.
        $pageId = $this->scopeConfig->getValue(PageHelper::XML_PATH_NO_ROUTE_PAGE, ScopeInterface::SCOPE_STORE);
        $page   = $this->pageHelper->prepareResultPage($this, $pageId);
        if (!$page instanceof Page) {
            $page = $this->pageFactory->create();
            $page->addHandle(self::DEFAULT_NO_ROUTE_HANDLE);
        }
        $page->setStatusHeader(410, '1.1', 'Gone');
        $page->setHeader('Status', '410 Gone');
        $page->setHeader('Cache-Control', self::NO_STORE, true);

        return $page;
    }
}

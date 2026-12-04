<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller;

use Magento\Framework\App\Action\Redirect;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\RouterInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Model\Http\RequestMatcher;

/**
 * Serves always-apply redirect rules, ahead of Magento's own URL rewrites.
 *
 * Registered in the frontend RouterList at 18, before `urlrewrite` (20), so a rule over a live
 * product or CMS URL wins over the page. GET and HEAD only.
 *
 * It asks the matcher once per request, on the first routing pass. The front controller runs every
 * router again after each forward (a URL rewrite's internal path, a controller's `noroute`); by
 * then the request is routed, and asking again would cost a lookup for an answer that can't
 * change. A store view with no active always-apply rules costs nothing: the matcher answers from
 * its cache without a query.
 */
class Router implements RouterInterface
{
    /**
     * @param RequestMatcher $requestMatcher
     * @param ActionFactory $actionFactory
     * @param HttpResponse $response
     */
    public function __construct(
        private readonly RequestMatcher $requestMatcher,
        private readonly ActionFactory $actionFactory,
        private readonly HttpResponse $response
    ) {
    }

    /**
     * Answer the request from an always-apply rule, or leave it to the routers after this one.
     *
     * A redirect is sent the way core's `urlrewrite` router sends its own: on the response, with a
     * redirect action, and counted here. A 410 is served by Controller\Redirect\Index, returned
     * directly rather than forwarded, so no later router (a URL rewrite of the same path, say) can
     * take the request in between; the controller counts it.
     *
     * @param RequestInterface $request
     * @return ActionInterface|null
     */
    public function match(RequestInterface $request): ?ActionInterface
    {
        if (!$request instanceof HttpRequest || !$this->isFirstPass($request)) {
            return null;
        }

        $result = $this->requestMatcher->match(
            $request,
            (string) $request->getPathInfo(),
            RedirectMatcherInterface::STAGE_ALWAYS
        );
        if ($result === null) {
            return null;
        }

        if ($result->getStatusCode() === 410) {
            $this->requestMatcher->routeToAnswer($request, $result);

            return $this->actionFactory->create(Index::class);
        }

        $this->response->setRedirect($this->requestMatcher->redirectLocation($result), $result->getStatusCode());
        $request->setDispatched(true);
        $this->requestMatcher->countServed($result);

        return $this->actionFactory->create(Redirect::class);
    }

    /**
     * Whether no router has routed or forwarded the request yet.
     *
     * Each check covers one way a request is moved on: a router that matched names the module
     * (the standard and CMS routers, a not-found handler); a forward records where it came from
     * (a controller's `noroute`, a forward result); a URL rewrite replaces the path info with its
     * internal target. On the first pass none has happened, and the path info is the path the
     * visitor asked for.
     *
     * @param HttpRequest $request
     * @return bool
     */
    private function isFirstPass(HttpRequest $request): bool
    {
        return (string) $request->getModuleName() === ''
            && empty($request->getBeforeForwardInfo())
            && $request->getPathInfo() === $request->getOriginalPathInfo();
    }
}

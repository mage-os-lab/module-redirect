<?php

declare(strict_types=1);

namespace MageOS\Redirect\Router;

use Magento\Framework\App\Area;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Router\NoRouteHandlerInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Http\RequestMatcher;

/**
 * Serves not-found-only redirect rules when Magento would answer 404.
 *
 * A 404 is decided by a controller forwarding to `noroute` (a product that fails to load, an
 * unknown path), which ends in core's DefaultRouter asking each not-found handler in turn. This one
 * runs at 50, before core's default (100), which serves the CMS not-found page. On a match it hands
 * the answer to Controller\Redirect\Index and claims the request; otherwise core's handler serves
 * the 404 as before.
 *
 * Registered in the global NoRouteHandlerList, where core declares the list (an area-level
 * declaration would replace core's handlers instead of joining them, PLAN-I §5.3), so it checks
 * the area itself and claims frontend requests only.
 *
 * It claims a request at most once. Once routed to the answer controller — by this handler, or by
 * a visitor requesting the controller's URL directly — a request is left to core: a controller
 * with nothing to serve answers 404, and that 404 comes back through the handlers. Claiming it
 * again would loop until the front controller gives up after 100 passes.
 */
class NoRouteHandler implements NoRouteHandlerInterface
{
    /**
     * @param State $appState
     * @param RequestMatcher $requestMatcher
     */
    public function __construct(
        private readonly State $appState,
        private readonly RequestMatcher $requestMatcher
    ) {
    }

    /**
     * Claim a storefront 404 that a not-found-only rule answers.
     *
     * The path matched is the one the visitor asked for (the original path info, store code
     * removed), not the internal path a URL rewrite may have forwarded to: by the time a disabled
     * product's URL 404s, its path info is `catalog/product/view/id/N`.
     *
     * @param RequestInterface $request
     * @return bool True when the request is now routed to the answer controller
     */
    public function process(RequestInterface $request)
    {
        if (!$this->isStorefront()
            || !$request instanceof HttpRequest
            || $this->requestMatcher->isRoutedToAnswer($request)
        ) {
            return false;
        }

        $result = $this->requestMatcher->match(
            $request,
            (string) $request->getOriginalPathInfo(),
            RedirectMatcherInterface::STAGE_NOT_FOUND
        );
        if ($result === null) {
            return false;
        }
        $this->requestMatcher->routeToAnswer($request, $result);

        return true;
    }

    /**
     * Whether the request is a storefront one.
     *
     * An unset area is not the storefront: the handler list is global, and nothing outside the
     * storefront may be redirected by it.
     *
     * @return bool
     */
    private function isStorefront(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_FRONTEND;
        } catch (LocalizedException) {
            return false;
        }
    }
}

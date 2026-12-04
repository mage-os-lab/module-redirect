<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Http;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\PathInfo;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Controller\Redirect\Index;
use MageOS\Redirect\Model\MatchResult;

/**
 * The storefront's side of matching, shared by the router (Controller\Router), the not-found
 * handler (Router\NoRouteHandler) and the controller that serves their answers
 * (Controller\Redirect\Index).
 *
 * It owns the rules those three must never disagree about: which requests are asked about, how a
 * request becomes the matcher's path, query and store view, how an answer reaches the controller,
 * what a redirect answer must carry, and that a served answer is counted once.
 */
class RequestMatcher
{
    /**
     * The status codes answered with a redirect; the only other answer is 410.
     */
    public const REDIRECT_STATUSES = MatchResult::REDIRECT_CODES;

    /**
     * @param RedirectMatcherInterface $matcher
     * @param StoreManagerInterface $storeManager
     * @param PathInfo $pathInfo
     * @param MatchHolder $matchHolder
     * @param HitRecorderInterface $hitRecorder
     */
    public function __construct(
        private readonly RedirectMatcherInterface $matcher,
        private readonly StoreManagerInterface $storeManager,
        private readonly PathInfo $pathInfo,
        private readonly MatchHolder $matchHolder,
        private readonly HitRecorderInterface $hitRecorder
    ) {
    }

    /**
     * Ask the matcher about a storefront request; null when nothing applies.
     *
     * Only GET and HEAD are asked about: a redirect answers a visitor following a link, and
     * redirecting a POST would drop a submitted form. The query is the request's own, as sent (core
     * computes it the same way for the request string); the store view is the one Magento resolved
     * for the request.
     *
     * @param HttpRequest $request
     * @param string $path The path to match: store code removed, as Magento's path info has it
     * @param string $stage RedirectMatcherInterface::STAGE_ALWAYS or STAGE_NOT_FOUND
     * @return MatchResultInterface|null
     */
    public function match(HttpRequest $request, string $path, string $stage): ?MatchResultInterface
    {
        if (!$request->isGet() && !$request->isHead()) {
            return null;
        }
        $query = ltrim($this->pathInfo->getQueryString((string) $request->getRequestUri()), '?');

        return $this->matcher->match($path, $query, $this->storeId(), $stage);
    }

    /**
     * Hand an answer to Controller\Redirect\Index and route the request there.
     *
     * The answer goes into the request-scoped MatchHolder, never into the request, so nothing a
     * visitor sends can stand in for it.
     *
     * @param HttpRequest $request
     * @param MatchResultInterface $result
     * @return void
     */
    public function routeToAnswer(HttpRequest $request, MatchResultInterface $result): void
    {
        $this->matchHolder->hold($result);
        // The names the standard router would set had it matched the controller's URL itself, so
        // the full action name, and with it the layout handle, is the controller's.
        $request->setRouteName(Index::ROUTE_ID);
        $request->setModuleName(Index::FRONT_NAME);
        $request->setControllerName(Index::CONTROLLER);
        $request->setActionName(Index::ACTION);
        $request->setControllerModule(Index::MODULE);
    }

    /**
     * Whether the request has already been routed to the answer controller.
     *
     * Routed by a hook point, or by a visitor requesting the controller's URL directly. Such a
     * request is never matched again: if the controller found nothing to serve, it answers
     * 404, and that 404 must be core's, not another trip through the not-found handler.
     *
     * @param HttpRequest $request
     * @return bool
     */
    public function isRoutedToAnswer(HttpRequest $request): bool
    {
        return $request->getModuleName() === Index::FRONT_NAME;
    }

    /**
     * The location of a redirect answer.
     *
     * MatchResultInterface promises a location for every redirect status and nothing else, and the
     * matcher has already made it absolute and safe. An answer that breaks that promise is a matcher
     * defect, and fails loudly here rather than sending a visitor nowhere.
     *
     * @param MatchResultInterface $result
     * @throws \LogicException The answer is not a redirect with a location
     * @return string
     */
    public function redirectLocation(MatchResultInterface $result): string
    {
        $status   = $result->getStatusCode();
        $location = (string) $result->getLocation();
        if (!\in_array($status, self::REDIRECT_STATUSES, true) || $location === '') {
            throw new \LogicException(\sprintf(
                'MageOS_Redirect: rule %s was answered with status %d and %s; a redirect needs 301, 302, '
                . '303, 307 or 308 and a location.',
                (string) $result->getRedirectId(),
                $status,
                $location === '' ? 'no location' : 'a location'
            ));
        }

        return $location;
    }

    /**
     * Count an answer served to this request, in the store view that served it.
     *
     * Called once per response. An answer without a rule (the automatic redirect for a disabled
     * product) has nothing to count. The recorder checks the store's counting switch and logs its
     * own failures, so a counter never breaks a redirect.
     *
     * @param MatchResultInterface $result
     * @return void
     */
    public function countServed(MatchResultInterface $result): void
    {
        $redirectId = $result->getRedirectId();
        if ($redirectId !== null) {
            $this->hitRecorder->record($redirectId, $this->storeId());
        }
    }

    /**
     * The store view Magento resolved for the request.
     *
     * @return int
     */
    private function storeId(): int
    {
        return (int) $this->storeManager->getStore()->getId();
    }
}

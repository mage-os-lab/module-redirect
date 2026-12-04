<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Http;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use MageOS\Redirect\Api\Data\MatchResultInterface;

/**
 * Hands a matched answer from the storefront's hook points to the controller that serves it.
 *
 * The not-found handler (and the router, for an always-apply 410) decides the answer while Magento
 * is still routing; the answer is served a step later by Controller\Redirect\Index. This holds it in
 * between, inside the process, so the controller never reads a target from the request: anything a
 * visitor can send (a parameter, a path segment) could otherwise name the redirect's destination,
 * which is an open redirect.
 *
 * Request-scoped: take() empties it, and a long-lived worker resets it after every request, so an
 * answer can never be served to a later request.
 */
class MatchHolder implements ResetAfterRequestInterface
{
    /**
     * The answer waiting to be served, if any.
     *
     * @var MatchResultInterface|null
     */
    private ?MatchResultInterface $result = null;

    /**
     * Keep the answer for the controller that serves it in this request.
     *
     * @param MatchResultInterface $result
     * @return void
     */
    public function hold(MatchResultInterface $result): void
    {
        $this->result = $result;
    }

    /**
     * Give the held answer to the one controller that serves it, leaving the holder empty.
     *
     * Null means nothing was matched for this request: the controller was requested directly, and
     * answers 404.
     *
     * @return MatchResultInterface|null
     */
    public function take(): ?MatchResultInterface
    {
        $result       = $this->result;
        $this->result = null;

        return $result;
    }

    /**
     * Forget any answer between requests, so a worker never serves one request's match to the next.
     *
     * @return void
     */
    public function _resetState(): void
    {
        $this->result = null;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\Hit\Recorder;
use MageOS\Redirect\Model\Http\MatchHolder;
use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Model\Redirect\PatternIndex;

/**
 * Ends a request as a long-lived worker does: the request-scoped state is reset, caches are kept.
 *
 * Under PHP-FPM every request starts in a new process; in a worker (and in an integration test that ends
 * a request by hand) the same objects serve the next request, and PLAN-I §6.3 has the classes
 * named here reset their state after each one. What survives is what survives in production between
 * requests: the "Redirect Rules" cache type and the database. So a test that changes a rule and then
 * asks the matcher proves the cache was cleaned by the change, not merely forgotten with the process.
 */
trait CrossesRequestBoundaries
{
    /**
     * The request-scoped classes PLAN-I §6.3 names, plus Hit\Recorder.
     *
     * The recorder counts a rule once per response (Gate 4, R-security M2), so a test that stands for
     * several responses must end each one here, as production does.
     *
     * @return string[]
     */
    protected function requestScopedClasses(): array
    {
        return [MatchHolder::class, Matcher::class, PatternIndex::class, Recorder::class];
    }

    /**
     * Reset the shared instances of the request-scoped classes, as the worker does after a response.
     *
     * One that does not implement ResetAfterRequestInterface is left alone here; AC-20 fails on it.
     *
     * @return void
     */
    protected function endRequest(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        foreach ($this->requestScopedClasses() as $class) {
            $instance = $objectManager->get($class);
            if ($instance instanceof ResetAfterRequestInterface) {
                $instance->_resetState();
            }
        }
    }
}

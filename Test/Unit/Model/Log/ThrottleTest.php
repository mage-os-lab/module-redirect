<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Log;

use Magento\Framework\App\CacheInterface;
use MageOS\Redirect\Model\Log\Throttle;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A rule that is skipped on every request is logged once an hour, not once per request
 * (PLAN-I §6.4 step 6).
 */
class ThrottleTest extends TestCase
{
    public function testTheFirstWarningIsLoggedAndRemembered(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('load')->with('mageos_redirect_log_5')->willReturn(false);
        $cache->expects($this->once())->method('save')
            ->with('1', 'mageos_redirect_log_5', [Throttle::CACHE_TAG], 3600);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Rule 5 skipped.', ['redirect_id' => 5, 'store_id' => 2]);

        (new Throttle($cache, $logger))->warning(5, 'Rule 5 skipped.', ['store_id' => 2]);
    }

    public function testARuleLoggedWithinTheHourIsNotLoggedAgain(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn('1');
        $cache->expects($this->never())->method('save');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        (new Throttle($cache, $logger))->warning(5, 'Rule 5 skipped.');
    }

    public function testTheRuleIdCannotBeOverriddenByTheContext(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('x', ['redirect_id' => 5]);

        (new Throttle($cache, $logger))->warning(5, 'x', ['redirect_id' => 9]);
    }

    public function testACriticalIsLoggedOnceAnHourUnderItsOwnMark(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('load')->with('mageos_redirect_log_critical_5')->willReturn(false);
        $cache->expects($this->once())->method('save')
            ->with('1', 'mageos_redirect_log_critical_5', [Throttle::CACHE_TAG], 3600);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical')
            ->with('Hit failed.', ['redirect_id' => 5, 'store_id' => 2]);
        $logger->expects($this->never())->method('warning');

        (new Throttle($cache, $logger))->critical(5, 'Hit failed.', ['store_id' => 2]);
    }

    public function testACriticalWithinTheHourIsNotLoggedAgainButAWarningOfTheSameRuleIs(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(
            static fn (string $key): string|false => $key === 'mageos_redirect_log_critical_5' ? '1' : false
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');
        $logger->expects($this->once())->method('warning');
        $throttle = new Throttle($cache, $logger);

        $throttle->critical(5, 'Hit failed.');
        $throttle->warning(5, 'Rule 5 skipped.');
    }

    public function testAnythingNotTiedToOneRuleIsNamedByAString(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->once())->method('load')->with('mageos_redirect_log_invalid_utf8')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Not UTF-8.', ['store_id' => 1]);

        (new Throttle($cache, $logger))->warning('invalid_utf8', 'Not UTF-8.', ['store_id' => 1]);
    }

    public function testABrokenCacheNeverStopsTheWarning(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willThrowException(new \RuntimeException('cache down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new Throttle($cache, $logger))->warning(5, 'Rule 5 skipped.');
    }
}

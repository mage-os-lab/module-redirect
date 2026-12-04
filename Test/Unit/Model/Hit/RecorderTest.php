<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Hit;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Hit\Recorder;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\ResourceModel\Hit;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The recorder owns the switch check and the failure handling (PLAN-I §6.13): callers have neither.
 */
class RecorderTest extends TestCase
{
    /**
     * @return void
     */
    public function testItCountsOnceWithTheUtcTimeWhenCountingIsOn(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects($this->once())->method('isHitCountingEnabled')->with(4)->willReturn(true);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->once())->method('increment')->with(12, 4, '2026-11-07 09:30:00');
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->expects($this->once())->method('gmtDate')->willReturn('2026-11-07 09:30:00');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        (new Recorder($config, $hit, $dateTime, $this->throttle($logger)))->record(12, 4);
    }

    /**
     * Off means no write, no clock read, no log.
     *
     * @return void
     */
    public function testItDoesNothingWhenCountingIsOff(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(false);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->never())->method('increment');
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->expects($this->never())->method('gmtDate');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        (new Recorder($config, $hit, $dateTime, $this->throttle($logger)))->record(12, 4);
    }

    /**
     * @return void
     */
    public function testAFailedWriteIsLoggedAtCriticalWithTheIdsAndNotRethrown(): void
    {
        $failure = new \RuntimeException('Deadlock found');
        $config  = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createStub(Hit::class);
        $hit->method('increment')->willThrowException($failure);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn('2026-11-07 09:30:00');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('critical')
            ->with(
                $this->stringContains('Deadlock found'),
                ['redirect_id' => 12, 'store_id' => 4, 'exception' => $failure]
            );

        (new Recorder($config, $hit, $dateTime, $this->throttle($logger)))->record(12, 4);
    }

    /**
     * What an admin reads in the log names the rule, the store view and the cause.
     *
     * @return void
     */
    public function testTheLoggedMessageIsExact(): void
    {
        $failure = new \RuntimeException('Deadlock found');
        $config  = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createStub(Hit::class);
        $hit->method('increment')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical')->with(
            'MageOS_Redirect: a hit on redirect rule 12 in store view 4 could not be counted; '
            . 'the redirect was served regardless: Deadlock found',
            ['redirect_id' => 12, 'store_id' => 4, 'exception' => $failure]
        );

        (new Recorder($config, $hit, $this->createStub(DateTime::class), $this->throttle($logger)))->record(12, 4);
    }

    /**
     * One response, one count: the same rule in the same store view again in a request is skipped.
     *
     * @return void
     */
    public function testTheSameRuleAndStoreViewIsCountedOncePerRequest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->exactly(3))->method('increment')->willReturnCallback(
            function (int $redirectId, int $storeId): void {
                $this->assertContains([$redirectId, $storeId], [[12, 4], [13, 4], [12, 5]]);
            }
        );
        $recorder = new Recorder(
            $config,
            $hit,
            $this->createStub(DateTime::class),
            $this->throttle($this->createStub(LoggerInterface::class))
        );

        $recorder->record(12, 4);
        $recorder->record(12, 4);
        $recorder->record(13, 4);
        $recorder->record(12, 5);
        $recorder->record(12, 4);
    }

    /**
     * A worker serves many requests in one process: the next one counts again after the reset.
     *
     * @return void
     */
    public function testTheNextRequestCountsAgainAfterTheReset(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->exactly(2))->method('increment');
        $recorder = new Recorder(
            $config,
            $hit,
            $this->createStub(DateTime::class),
            $this->throttle($this->createStub(LoggerInterface::class))
        );

        $recorder->record(12, 4);
        $recorder->_resetState();
        $recorder->record(12, 4);
    }

    /**
     * A write that failed is logged once and not tried again for the same response.
     *
     * @return void
     */
    public function testAFailedWriteIsNotRetriedWithinTheRequest(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->once())->method('increment')->willThrowException(new \RuntimeException('x'));
        $recorder = new Recorder(
            $config,
            $hit,
            $this->createStub(DateTime::class),
            $this->throttle($this->createStub(LoggerInterface::class))
        );

        $recorder->record(12, 4);
        $recorder->record(12, 4);
    }

    /**
     * The framework's date helper may return a timestamp; the write takes text.
     *
     * @return void
     */
    public function testTheTimeIsHandedOverAsText(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createMock(Hit::class);
        $hit->expects($this->once())->method('increment')->with(12, 4, '1794000000');
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(1794000000);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        (new Recorder($config, $hit, $dateTime, $this->throttle($logger)))->record(12, 4);
    }

    /**
     * A broken settings read is also a failure of the counter, not of the redirect.
     *
     * @return void
     */
    public function testAFailureReadingTheSwitchIsLoggedToo(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willThrowException(new \LogicException('no scope'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        (new Recorder(
            $config,
            $this->createStub(Hit::class),
            $this->createStub(DateTime::class),
            $this->throttle($logger)
        ))->record(1, 1);
    }

    /**
     * Even an Error (a TypeError, say) must not reach the response.
     *
     * @return void
     */
    public function testAnErrorIsCaughtToo(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createStub(Hit::class);
        $hit->method('increment')->willThrowException(new \TypeError('bad'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        (new Recorder($config, $hit, $this->createStub(DateTime::class), $this->throttle($logger)))->record(1, 1);
    }

    /**
     * A database fault fails every hit on a rule, so the critical log is written once per rule per
     * hour, not once per redirect (PLAN-I §6.11); another rule is logged on its own.
     *
     * @return void
     */
    public function testAFailingWriteIsLoggedOncePerRulePerHour(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('isHitCountingEnabled')->willReturn(true);
        $hit = $this->createStub(Hit::class);
        $hit->method('increment')->willThrowException(new \RuntimeException('down'));
        /** @var array<string, string> $logged */
        $logged = [];
        $cache  = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(
            static function (string $key) use (&$logged): string|false {
                return $logged[$key] ?? false;
            }
        );
        $cache->method('save')->willReturnCallback(
            static function (string $data, string $key) use (&$logged): bool {
                $logged[$key] = $data;

                return true;
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('critical');
        $recorder = new Recorder(
            $config,
            $hit,
            $this->createStub(DateTime::class),
            new Throttle($cache, $logger)
        );

        $recorder->record(12, 4);
        $recorder->record(12, 4);
        $recorder->record(13, 4);
        $recorder->record(12, 1);
    }

    /**
     * A throttle over a cache that has never logged anything.
     *
     * @param LoggerInterface $logger
     * @return Throttle
     */
    private function throttle(LoggerInterface $logger): Throttle
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturn(false);

        return new Throttle($cache, $logger);
    }
}

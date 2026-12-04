<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Cron;

use MageOS\Redirect\Cron\ExpireRules;
use MageOS\Redirect\Model\Expiry\Deactivator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The cron entry point: runs the deactivator and logs one summary line.
 */
class ExpireRulesTest extends TestCase
{
    /**
     * @return void
     */
    public function testItRunsTheDeactivatorAndLogsHowManyWereDeactivated(): void
    {
        $deactivator = $this->createMock(Deactivator::class);
        $deactivator->expects($this->once())->method('deactivate')->willReturn(3);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($this->stringContains('deactivated 3 redirect rules'));

        (new ExpireRules($deactivator, $logger))->execute();
    }

    /**
     * @return void
     */
    public function testItSaysRuleInTheSingular(): void
    {
        $deactivator = $this->createStub(Deactivator::class);
        $deactivator->method('deactivate')->willReturn(1);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with($this->stringContains('deactivated 1 redirect rule.'));

        (new ExpireRules($deactivator, $logger))->execute();
    }

    /**
     * A failed run is not swallowed: cron records the job as failed.
     *
     * @return void
     */
    public function testAFailureIsNotCaught(): void
    {
        $deactivator = $this->createStub(Deactivator::class);
        $deactivator->method('deactivate')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');

        $this->expectException(\RuntimeException::class);
        (new ExpireRules($deactivator, $logger))->execute();
    }
}

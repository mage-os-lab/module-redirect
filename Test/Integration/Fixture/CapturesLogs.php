<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\Logger\Monolog;
use Magento\TestFramework\Helper\Bootstrap;
use Monolog\Handler\TestHandler;
use Psr\Log\LoggerInterface;

/**
 * Captures what is logged while a test runs, at every level, from every class.
 *
 * A Monolog TestHandler is pushed onto the logger Magento's Psr\Log\LoggerInterface writes to, so a
 * class is observed through its real logger, without knowing how it was given one. Records still
 * reach the usual log files.
 */
trait CapturesLogs
{
    /**
     * @var TestHandler|null
     */
    private ?TestHandler $logs = null;

    /**
     * Start capturing.
     *
     * @return void
     */
    protected function captureLogs(): void
    {
        $this->logs = new TestHandler();
        foreach ($this->loggers() as $logger) {
            $logger->pushHandler($this->logs);
        }
    }

    /**
     * Stop capturing.
     *
     * @return void
     */
    protected function releaseLogs(): void
    {
        if ($this->logs !== null) {
            foreach ($this->loggers() as $logger) {
                $kept = array_filter(
                    $logger->getHandlers(),
                    fn ($handler): bool => $handler !== $this->logs
                );
                $logger->setHandlers(array_values($kept));
            }
            $this->logs = null;
        }
    }

    /**
     * The loggers a class under test can be given.
     *
     * The integration framework replaces the shared Psr\Log\LoggerInterface with its own logger
     * ("integration-tests"), which is not Magento\Framework\Logger\Monolog; a class that injects
     * LoggerInterface writes to the former, one that injects Monolog to the latter.
     *
     * @return \Monolog\Logger[]
     */
    private function loggers(): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $loggers       = [];
        foreach ([Monolog::class, LoggerInterface::class] as $type) {
            $logger = $objectManager->get($type);
            if ($logger instanceof \Monolog\Logger && !\in_array($logger, $loggers, true)) {
                $loggers[] = $logger;
            }
        }

        return $loggers;
    }

    /**
     * The messages captured so far at the level, e.g. 'CRITICAL'; all levels when null.
     *
     * @param string|null $levelName
     * @return string[]
     */
    protected function loggedMessages(?string $levelName = null): array
    {
        $messages = [];
        foreach ($this->logs?->getRecords() ?? [] as $record) {
            if ($levelName === null || $record['level_name'] === $levelName) {
                $messages[] = (string) $record['message'];
            }
        }

        return $messages;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Observer\Cache;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\Redirect\Model\Cache\PagePurger;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\RulesChange;
use MageOS\Redirect\Observer\Cache\CleanAfterRulesChanged;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every change cleans the whole rule cache — the matcher's compiled patterns and per-store answers
 * would otherwise go stale — writes a fresh generation token, and hands the change to the page
 * purge, whose failure never turns a committed save into a failed one.
 *
 * @phpstan-import-type RuleState from RulesChange
 */
class CleanAfterRulesChangedTest extends TestCase
{
    public function testTheRuleCacheIsCleanedWholeAndTheChangePurged(): void
    {
        $change = new RulesChange([]);
        $cache  = $this->createMock(RedirectRules::class);
        $cache->expects($this->once())->method('clean')->with();
        $purger = $this->createMock(PagePurger::class);
        $purger->expects($this->once())->method('purge')->with($this->identicalTo($change));

        (new CleanAfterRulesChanged($cache, $purger, $this->createStub(LoggerInterface::class)))
            ->execute($this->observer($change));
    }

    /**
     * A build that read the database before the change must not save its entry after the clean:
     * the token it read is gone, and a new one is there.
     */
    public function testAFreshGenerationTokenIsWrittenRightAfterTheClean(): void
    {
        $calls = [];
        $cache = $this->createStub(RedirectRules::class);
        $cache->method('clean')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'clean';

            return true;
        });
        $cache->method('save')->willReturnCallback(
            static function (string $data, string $key) use (&$calls): bool {
                $calls[] = [$key, $data];

                return true;
            }
        );

        $purger = $this->createStub(PagePurger::class);
        $purger->method('purge')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'purge';
        });
        $observer = new CleanAfterRulesChanged($cache, $purger, $this->createStub(LoggerInterface::class));

        $observer->execute($this->observer(new RulesChange([])));
        $first = $calls[1][1];
        $observer->execute($this->observer(new RulesChange([])));

        $this->assertSame('clean', $calls[0]);
        $this->assertSame(RedirectRules::GENERATION_KEY, $calls[1][0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $first);
        $this->assertSame('purge', $calls[2], 'The token is written before the purge.');
        $this->assertNotSame($first, $calls[4][1], 'Every clean writes a new token.');
    }

    /**
     * The change is committed and the rule cache already clean: reporting the save as failed would
     * be wrong, and the pages not purged are the log's and the admin's to know.
     */
    public function testAFailedPurgeIsLoggedWithTheExceptionAndPathsAndNotRethrown(): void
    {
        $failure = new \RuntimeException('Varnish unreachable');
        $change  = new RulesChange([
            ['redirect_id' => 1, 'before' => null, 'after' => $this->state('old-page')],
            ['redirect_id' => 2, 'before' => $this->state('was-here'), 'after' => null],
        ]);
        $cache = $this->createMock(RedirectRules::class);
        $cache->expects($this->once())->method('clean');
        $purger = $this->createStub(PagePurger::class);
        $purger->method('purge')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Varnish unreachable'),
            ['exception' => $failure, 'paths' => ['old-page', 'was-here']]
        );

        (new CleanAfterRulesChanged($cache, $purger, $logger))->execute($this->observer($change));
    }

    /**
     * What an admin reads: the cause, then what to do. A rule that changed path is named by where
     * it is now.
     */
    public function testTheLoggedMessageIsExactAndNamesTheRulesNewPath(): void
    {
        $failure = new \RuntimeException('Varnish unreachable');
        $change  = new RulesChange([
            ['redirect_id' => 1, 'before' => $this->state('was-here'), 'after' => $this->state('now-here')],
        ]);
        $purger = $this->createStub(PagePurger::class);
        $purger->method('purge')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'MageOS_Redirect: the cached pages for a redirect rule change could not be purged: '
            . 'Varnish unreachable The rules are saved; refresh Page Cache under System > Cache '
            . 'Management to make the affected URLs redirect now.',
            ['exception' => $failure, 'paths' => ['now-here']]
        );

        (new CleanAfterRulesChanged($this->createStub(RedirectRules::class), $purger, $logger))
            ->execute($this->observer($change));
    }

    public function testAnEventWithoutAChangeFailsLoudly(): void
    {
        $cache = $this->createMock(RedirectRules::class);
        $cache->expects($this->never())->method('clean');
        $purger = $this->createMock(PagePurger::class);
        $purger->expects($this->never())->method('purge');

        $this->expectException(\LogicException::class);

        (new CleanAfterRulesChanged($cache, $purger, $this->createStub(LoggerInterface::class)))
            ->execute($this->observer(null));
    }

    /**
     * @param RulesChange|null $change
     * @return Observer
     */
    private function observer(?RulesChange $change): Observer
    {
        return new Observer(['event' => new Event([RulesChange::EVENT_KEY => $change])]);
    }

    /**
     * An active always-apply exact rule's state.
     *
     * @param string $path
     * @return mixed[]
     * @phpstan-return RuleState
     */
    private function state(string $path): array
    {
        return [
            'request_path'   => $path,
            'store_ids'      => [1],
            'is_wildcard'    => false,
            'literal_prefix' => $path,
            'not_found_only' => false,
            'is_active'      => true,
        ];
    }
}

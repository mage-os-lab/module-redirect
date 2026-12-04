<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Cache;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\RulesChange;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Everything that depends on the rules hangs off one event per change (PLAN-I §6.13): a bulk
 * operation that dispatched per rule would clean the rule cache and rebuild every sitemap a thousand
 * times, and one that dispatched nothing would leave both stale.
 *
 * @phpstan-import-type RuleChange from RulesChange
 */
class ChangeBufferTest extends TestCase
{
    /**
     * The changes of every event dispatched, in order.
     *
     * @var array<int, array<int, mixed[]>>
     */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->dispatched = [];
    }

    public function testOutsideCollectEachChangeIsDispatchedAtOnce(): void
    {
        $buffer = $this->buffer();

        $buffer->record($this->change(1));
        $buffer->record($this->change(2));

        $this->assertSame([[$this->change(1)], [$this->change(2)]], $this->dispatched);
    }

    public function testCollectDispatchesOneEventForEverythingItsWorkChanged(): void
    {
        $buffer = $this->buffer();

        $returned = $buffer->collect(function () use ($buffer): string {
            $buffer->record($this->change(1));
            $buffer->record($this->change(2));
            $buffer->record($this->change(3));
            $this->assertSame([], $this->dispatched, 'Nothing is dispatched while the work runs.');

            return 'done';
        });

        $this->assertSame('done', $returned);
        $this->assertSame([[$this->change(1), $this->change(2), $this->change(3)]], $this->dispatched);
    }

    public function testWorkThatChangesNothingDispatchesNothing(): void
    {
        $this->buffer()->collect(static fn (): mixed => null);

        $this->assertSame([], $this->dispatched);
    }

    public function testANestedCollectJoinsTheOuterOne(): void
    {
        $buffer = $this->buffer();

        $buffer->collect(function () use ($buffer): void {
            $buffer->record($this->change(1));
            $inner = $buffer->collect(function () use ($buffer): int {
                $buffer->record($this->change(2));
                return 7;
            });
            $this->assertSame(7, $inner);
            $this->assertSame([], $this->dispatched, 'The inner collect() must not dispatch.');
            $buffer->record($this->change(3));
        });

        $this->assertSame([[$this->change(1), $this->change(2), $this->change(3)]], $this->dispatched);
    }

    public function testWorkThatThrowsStillDispatchesWhatChangedThenRethrows(): void
    {
        $buffer  = $this->buffer();
        $failure = new \RuntimeException('Row 3 is invalid.');

        $caught = null;
        try {
            $buffer->collect(function () use ($buffer, $failure): int {
                $buffer->record($this->change(1));
                $buffer->record($this->change(2));
                throw $failure;
            });
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }
        $this->assertSame($failure, $caught, 'The work\'s exception was rethrown as it was.');

        $this->assertSame([[$this->change(1), $this->change(2)]], $this->dispatched);
    }

    public function testAfterAFailedCollectChangesAreDispatchedAtOnceAgain(): void
    {
        $buffer  = $this->buffer();
        $failure = new \RuntimeException('failed');
        try {
            $buffer->collect(static function () use ($failure): void {
                throw $failure;
            });
        } catch (\RuntimeException) {
            // Expected: the point is what the buffer does next.
        }

        $buffer->record($this->change(4));

        $this->assertSame([[$this->change(4)]], $this->dispatched);
    }

    public function testADispatchFailureAfterAFailedCollectIsLoggedAndTheWorksFailureRethrown(): void
    {
        $events = $this->createStub(EventManagerInterface::class);
        $events->method('dispatch')->willThrowException(new \RuntimeException('observer broke'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('critical')
            ->with($this->stringContains('observer broke'));
        $buffer  = new ChangeBuffer($events, $logger);
        $failure = new \DomainException('the cause');

        $this->expectExceptionObject($failure);

        $buffer->collect(function () use ($buffer, $failure): void {
            $buffer->record($this->change(1));
            throw $failure;
        });
    }

    public function testTheLogEntryForALostDispatchHasTheExactMessageAndBothFailures(): void
    {
        $dispatchFailure = new \RuntimeException('observer broke');
        $cause           = new \DomainException('the cause');
        $events          = $this->createStub(EventManagerInterface::class);
        $events->method('dispatch')->willThrowException($dispatchFailure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical')->with(
            'MageOS_Redirect: a bulk change failed, and the rule changes it had already committed '
            . 'could not be dispatched either; the rule cache and cached pages may be stale until '
            . 'the next change: observer broke',
            ['exception' => $dispatchFailure, 'cause' => $cause]
        );
        $buffer = new ChangeBuffer($events, $logger);

        $this->expectExceptionObject($cause);

        $buffer->collect(function () use ($buffer, $cause): void {
            $buffer->record($this->change(1));
            throw $cause;
        });
    }

    public function testResetStateOutsideACollectLeavesChangesDispatchedAtOnce(): void
    {
        $buffer = $this->buffer();

        $buffer->_resetState();
        $buffer->record($this->change(5));

        $this->assertSame([[$this->change(5)]], $this->dispatched);
    }

    public function testAChangeRecordedByAnObserverOfTheFlushIsDispatchedOnItsOwn(): void
    {
        $events = $this->createStub(EventManagerInterface::class);
        $buffer = new ChangeBuffer($events, $this->createStub(LoggerInterface::class));
        $events->method('dispatch')->willReturnCallback(
            function (string $name, array $data) use ($buffer): void {
                $this->dispatched[] = $data[RulesChange::EVENT_KEY]->getChanges();
                if (\count($this->dispatched) === 1) {
                    $buffer->record($this->change(9));
                }
            }
        );

        $buffer->collect(function () use ($buffer): void {
            $buffer->record($this->change(1));
        });

        $this->assertSame([[$this->change(1)], [$this->change(9)]], $this->dispatched);
    }

    public function testResetStateDropsHeldChangesAndEndsCollecting(): void
    {
        $buffer = $this->buffer();
        $buffer->collect(function () use ($buffer): void {
            $buffer->record($this->change(1));
            // A worker resets between requests: an interrupted collect() must not survive it.
            $buffer->_resetState();
        });

        $buffer->record($this->change(2));

        $this->assertSame([[$this->change(2)]], $this->dispatched);
    }

    /**
     * A buffer whose event manager records each event's changes.
     *
     * @return ChangeBuffer
     */
    private function buffer(): ChangeBuffer
    {
        $events = $this->createStub(EventManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(
            function (string $name, array $data): void {
                $this->assertSame(RulesChange::EVENT_NAME, $name);
                $this->assertInstanceOf(RulesChange::class, $data[RulesChange::EVENT_KEY]);
                $this->dispatched[] = $data[RulesChange::EVENT_KEY]->getChanges();
            }
        );

        return new ChangeBuffer($events, $this->createStub(LoggerInterface::class));
    }

    /**
     * A rule created as an always-apply rule for store view 1.
     *
     * @param int $redirectId
     * @return mixed[]
     * @phpstan-return RuleChange
     */
    private function change(int $redirectId): array
    {
        return [
            'redirect_id' => $redirectId,
            'before'      => null,
            'after'       => [
                'request_path'   => 'old-' . $redirectId,
                'store_ids'      => [1],
                'is_wildcard'    => false,
                'literal_prefix' => 'old-' . $redirectId,
                'not_found_only' => false,
                'is_active'      => true,
            ],
        ];
    }
}

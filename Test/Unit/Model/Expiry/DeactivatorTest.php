<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Expiry;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\Expiry\Deactivator;
use MageOS\Redirect\Model\ResourceModel\Expiry;
use MageOS\Redirect\Model\RulesChange;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The expiry run: batches, one UPDATE per batch, one event per run. The ChangeBuffer is the real
 * one, so the test sees the event that would be dispatched.
 */
class DeactivatorTest extends TestCase
{
    private const NOW = '2026-11-07 10:00:00';

    /**
     * @return void
     */
    public function testNothingDueMeansNoUpdateAndNoEvent(): void
    {
        $expiry = $this->createMock(Expiry::class);
        $expiry->expects($this->once())->method('fetchDue')->with(self::NOW, 500)->willReturn([]);
        $expiry->expects($this->never())->method('deactivate');
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->never())->method('dispatch');

        $this->assertSame(0, $this->deactivator($expiry, $events)->deactivate());
    }

    /**
     * @return void
     */
    public function testOneBatchIsOneUpdateAndOneEventWithBeforeActiveAfterInactive(): void
    {
        $due    = [3 => $this->state('a'), 8 => $this->state('b')];
        $expiry = $this->createMock(Expiry::class);
        $expiry->expects($this->exactly(2))->method('fetchDue')->with(self::NOW, 500)
            ->willReturnOnConsecutiveCalls($due, []);
        $expiry->expects($this->once())->method('deactivate')->with([3, 8], self::NOW)->willReturn(2);
        $dispatched = [];
        $events     = $this->capturingEvents($dispatched);

        $this->assertSame(2, $this->deactivator($expiry, $events)->deactivate());

        $this->assertCount(1, $dispatched);
        $changes = $dispatched[0]->getChanges();
        $this->assertSame([3, 8], array_column($changes, 'redirect_id'));
        $this->assertSame($this->state('a'), $changes[0]['before']);
        $this->assertSame(array_merge($this->state('a'), ['is_active' => false]), $changes[0]['after']);
        $this->assertTrue($changes[0]['before']['is_active']);
    }

    /**
     * Several batches still make one event, carrying every rule.
     *
     * @return void
     */
    public function testSeveralBatchesMakeOneEvent(): void
    {
        $expiry = $this->createMock(Expiry::class);
        $expiry->method('fetchDue')->willReturnOnConsecutiveCalls(
            [1 => $this->state('a')],
            [2 => $this->state('b')],
            []
        );
        $expiry->expects($this->exactly(2))->method('deactivate')->willReturn(1);
        $dispatched = [];

        $total = $this->deactivator($expiry, $this->capturingEvents($dispatched))->deactivate();

        $this->assertSame(2, $total);
        $this->assertCount(1, $dispatched);
        $this->assertSame([1, 2], array_column($dispatched[0]->getChanges(), 'redirect_id'));
    }

    /**
     * A batch that changed under the run (every rule renewed meanwhile) ends the loop, not spins it.
     *
     * @return void
     */
    public function testABatchThatAffectsNothingEndsTheRun(): void
    {
        $expiry = $this->createMock(Expiry::class);
        $expiry->expects($this->once())->method('fetchDue')->willReturn([1 => $this->state('a')]);
        $expiry->expects($this->once())->method('deactivate')->willReturn(0);
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->never())->method('dispatch');

        $this->assertSame(0, $this->deactivator($expiry, $events)->deactivate());
    }

    /**
     * A later batch failing is rethrown, and the batches already committed are still reported.
     *
     * @return void
     */
    public function testAFailureAfterAFirstBatchStillReportsTheFirstAndRethrows(): void
    {
        $expiry = $this->createStub(Expiry::class);
        $expiry->method('fetchDue')->willReturnOnConsecutiveCalls(
            [1 => $this->state('a')],
            $this->throwException(new \RuntimeException('lock wait timeout'))
        );
        $expiry->method('deactivate')->willReturn(1);
        $dispatched = [];

        try {
            $this->deactivator($expiry, $this->capturingEvents($dispatched))->deactivate();
            $this->fail('The failure should be rethrown.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('lock wait timeout', $failure->getMessage());
        }

        $this->assertCount(1, $dispatched);
        $this->assertSame([1], array_column($dispatched[0]->getChanges(), 'redirect_id'));
    }

    /**
     * The date helper may hand back a timestamp; the due query is asked in text.
     *
     * @return void
     */
    public function testTheClockIsAskedInText(): void
    {
        $expiry = $this->createMock(Expiry::class);
        $expiry->expects($this->once())->method('fetchDue')->with('1794045600', 500)->willReturn([]);
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(1794045600);

        $buffer      = new ChangeBuffer(
            $this->createStub(EventManagerInterface::class),
            $this->createStub(LoggerInterface::class)
        );
        $deactivator = new Deactivator($expiry, $buffer, $dateTime);

        $this->assertSame(0, $deactivator->deactivate());
    }

    /**
     * @param Expiry $expiry
     * @param EventManagerInterface $events
     * @return Deactivator
     */
    private function deactivator(Expiry $expiry, EventManagerInterface $events): Deactivator
    {
        $dateTime = $this->createStub(DateTime::class);
        $dateTime->method('gmtDate')->willReturn(self::NOW);

        return new Deactivator(
            $expiry,
            new ChangeBuffer($events, $this->createStub(LoggerInterface::class)),
            $dateTime
        );
    }

    /**
     * An event manager that keeps the RulesChange payloads it is given.
     *
     * @param RulesChange[] $dispatched
     * @return EventManagerInterface
     */
    private function capturingEvents(array &$dispatched): EventManagerInterface
    {
        $events = $this->createStub(EventManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(
            function (string $name, array $data = []) use (&$dispatched, $events) {
                $this->assertSame(RulesChange::EVENT_NAME, $name);
                $dispatched[] = $data[RulesChange::EVENT_KEY];
                return $events;
            }
        );

        return $events;
    }

    /**
     * An active rule's state.
     *
     * @param string $path
     * @return array{request_path: string, store_ids: int[], is_wildcard: bool, literal_prefix: string,
     *     not_found_only: bool, is_active: bool}
     */
    private function state(string $path): array
    {
        return [
            'request_path'   => $path,
            'store_ids'      => [0],
            'is_wildcard'    => false,
            'literal_prefix' => $path,
            'not_found_only' => false,
            'is_active'      => true,
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Observer\Cache;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Event\Observer;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\RulesChange;
use MageOS\Redirect\Observer\Cache\DispatchRulesChanged;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A committed save or delete becomes exactly the change its resource model recorded; a rule written
 * without one must not pass silently, or the caches and sitemaps would never hear of it.
 */
class DispatchRulesChangedTest extends TestCase
{
    public function testTheRecordedChangeIsDispatched(): void
    {
        $change = [
            'redirect_id' => 4,
            'before'      => null,
            'after'       => [
                'request_path'   => 'old',
                'store_ids'      => [0],
                'is_wildcard'    => false,
                'literal_prefix' => 'old',
                'not_found_only' => false,
                'is_active'      => true,
            ],
        ];
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->once())->method('dispatch')->with(
            RulesChange::EVENT_NAME,
            $this->callback(
                static fn (array $data): bool => $data[RulesChange::EVENT_KEY] instanceof RulesChange
                    && $data[RulesChange::EVENT_KEY]->getChanges() === [$change]
            )
        );

        (new DispatchRulesChanged(new ChangeBuffer($events, $this->createStub(LoggerInterface::class))))
            ->execute($this->observer(new DataObject(['id' => 4, RulesChange::MODEL_DATA_KEY => $change])));
    }

    /**
     * @dataProvider missingChanges
     * @param mixed $redirect
     */
    #[DataProvider('missingChanges')]
    public function testARuleWrittenWithoutItsChangeFailsLoudly(mixed $redirect): void
    {
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->never())->method('dispatch');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(RulesChange::MODEL_DATA_KEY);

        (new DispatchRulesChanged(new ChangeBuffer($events, $this->createStub(LoggerInterface::class))))
            ->execute($this->observer($redirect));
    }

    /**
     * @dataProvider namedRules
     * @param mixed $redirect
     * @param string $named
     */
    #[DataProvider('namedRules')]
    public function testTheFailureMessageNamesTheRuleAndTheDataKey(mixed $redirect, string $named): void
    {
        $events = $this->createStub(EventManagerInterface::class);

        try {
            (new DispatchRulesChanged(new ChangeBuffer($events, $this->createStub(LoggerInterface::class))))
                ->execute($this->observer($redirect));
            $this->fail('A rule without its change must throw.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'MageOS_Redirect: redirect rule ' . $named . ' was saved or deleted without its change under "'
                . RulesChange::MODEL_DATA_KEY . '"; '
                . 'the resource model records it, so the rule was written some other way.',
                $exception->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function namedRules(): array
    {
        return [
            'a rule with an ID' => [new DataObject(['id' => 4]), '4'],
            'no rule at all'    => [null, '(none)'],
        ];
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function missingChanges(): array
    {
        $after = ['request_path' => 'old'];

        return [
            'no change recorded'   => [new DataObject(['id' => 4])],
            'not an array'         => [self::rule('changed')],
            'no rule ID'           => [self::rule(['before' => null, 'after' => $after])],
            'no before side'       => [self::rule(['redirect_id' => 4, 'after' => $after])],
            'no after side'        => [self::rule(['redirect_id' => 4, 'before' => null])],
            'no rule on the event' => [null],
        ];
    }

    /**
     * A rule carrying the given value where its resource model leaves the change.
     *
     * @param mixed $change
     * @return DataObject
     */
    private static function rule(mixed $change): DataObject
    {
        return new DataObject(['id' => 4, RulesChange::MODEL_DATA_KEY => $change]);
    }

    /**
     * @param mixed $redirect
     * @return Observer
     */
    private function observer(mixed $redirect): Observer
    {
        return new Observer(['event' => new Event(['redirect' => $redirect])]);
    }
}

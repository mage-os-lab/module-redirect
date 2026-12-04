<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Model\ResourceModel\Db\Context;
use MageOS\Redirect\Model\ResourceModel\Expiry;
use MageOS\Redirect\Model\ResourceModel\Redirect;
use PHPUnit\Framework\TestCase;

/**
 * The two expiry statements: the read of due rules and the one-UPDATE deactivation.
 */
class ExpiryTest extends TestCase
{
    /**
     * @return void
     */
    public function testFetchDueSelectsOnlyActiveRulesPastTheirDateInIdOrder(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $conditions = [];
        $select->method('where')->willReturnCallback(
            function (string $condition, $value = null) use (&$conditions, $select) {
                $conditions[] = [$condition, $value];
                return $select;
            }
        );
        $select->expects($this->once())->method('order')->with('redirect_id ASC')->willReturnSelf();
        $select->expects($this->once())->method('limit')->with(500)->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([]);

        $this->assertSame([], $this->resource($connection)->fetchDue('2026-11-07 10:00:00', 500));
        $this->assertSame(
            [
                ['is_active = ?', 1],
                ['expires_at IS NOT NULL', null],
                ['expires_at <= ?', '2026-11-07 10:00:00'],
            ],
            $conditions
        );
    }

    /**
     * Rows come back as the change event's RuleState, store views included, typed.
     *
     * @return void
     */
    public function testFetchDueReturnsRuleStatesKeyedById(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([
            [
                'redirect_id' => '5', 'request_path' => 'old/*', 'is_wildcard' => '1',
                'literal_prefix' => 'old/', 'not_found_only' => '0', 'is_active' => '1',
            ],
            [
                'redirect_id' => '9', 'request_path' => 'gone', 'is_wildcard' => '0',
                'literal_prefix' => 'gone', 'not_found_only' => '1', 'is_active' => '1',
            ],
        ]);
        $redirectResource = $this->createMock(Redirect::class);
        $redirectResource->expects($this->once())->method('lookupStoreIds')->with([5, 9])
            ->willReturn([5 => [0], 9 => [1, 2]]);

        $due = $this->resource($connection, $redirectResource)->fetchDue('2026-11-07 10:00:00', 500);

        $this->assertSame(
            [
                5 => [
                    'request_path' => 'old/*', 'store_ids' => [0], 'is_wildcard' => true,
                    'literal_prefix' => 'old/', 'not_found_only' => false, 'is_active' => true,
                ],
                9 => [
                    'request_path' => 'gone', 'store_ids' => [1, 2], 'is_wildcard' => false,
                    'literal_prefix' => 'gone', 'not_found_only' => true, 'is_active' => true,
                ],
            ],
            $due
        );
    }

    /**
     * @return void
     */
    public function testDeactivateIsOneUpdateThatSetsUpdatedAtAndRechecksDueness(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('update')
            ->with(
                'mageos_redirect',
                ['is_active' => 0, 'updated_at' => '2026-11-07 10:00:00'],
                [
                    'redirect_id IN (?)' => [5, 9],
                    'is_active = ?'      => 1,
                    'expires_at <= ?'    => '2026-11-07 10:00:00',
                ]
            )
            ->willReturn(2);

        $this->assertSame(2, $this->resource($connection)->deactivate([5, 9], '2026-11-07 10:00:00'));
    }

    /**
     * @return void
     */
    public function testDeactivateWithNoIdsWritesNothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->never())->method('update');

        $this->assertSame(0, $this->resource($connection)->deactivate([], '2026-11-07 10:00:00'));
    }

    /**
     * @param AdapterInterface $connection
     * @param Redirect|null $redirectResource
     * @return Expiry
     */
    private function resource(AdapterInterface $connection, ?Redirect $redirectResource = null): Expiry
    {
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnArgument(0);
        $context = $this->createStub(Context::class);
        $context->method('getResources')->willReturn($resources);

        return new Expiry($context, $redirectResource ?? $this->createStub(Redirect::class));
    }
}

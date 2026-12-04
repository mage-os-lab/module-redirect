<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\Context;
use MageOS\Redirect\Model\ResourceModel\Hit;
use PHPUnit\Framework\TestCase;

/**
 * The counter write: one upsert statement that adds 1 and moves last_hit_at, and nothing else.
 */
class HitTest extends TestCase
{
    /**
     * @return void
     */
    public function testIncrementIsOneUpsertThatAddsOneAndMovesTheLastHit(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('insertOnDuplicate')
            ->with(
                'mageos_redirect_hit',
                ['redirect_id' => 7, 'store_id' => 3, 'hits' => 1, 'last_hit_at' => '2026-11-07 10:00:00'],
                $this->callback(static function (array $onDuplicate): bool {
                    return array_keys($onDuplicate) === ['hits', 'last_hit_at']
                        && (string) $onDuplicate['hits'] === 'hits + 1'
                        && $onDuplicate['last_hit_at'] === 'last_hit_at';
                })
            );
        $connection->expects($this->never())->method('select');
        $connection->expects($this->never())->method('fetchOne');
        $connection->expects($this->never())->method('fetchAll');

        $this->resource($connection)->increment(7, 3, '2026-11-07 10:00:00');
    }

    /**
     * A failed write reaches the caller (the recorder), not a silent false.
     *
     * @return void
     */
    public function testAFailedWriteIsThrown(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('insertOnDuplicate')->willThrowException(new \RuntimeException('deadlock'));

        $this->expectException(\RuntimeException::class);
        $this->resource($connection)->increment(1, 1, '2026-11-07 10:00:00');
    }

    /**
     * No connection configured is a named failure, not a call on false.
     *
     * @return void
     */
    public function testNoConnectionIsANamedFailure(): void
    {
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn(false);
        $context = $this->createStub(Context::class);
        $context->method('getResources')->willReturn($resources);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no database connection');
        (new Hit($context))->increment(1, 1, '2026-11-07 10:00:00');
    }

    /**
     * @param AdapterInterface $connection
     * @return Hit
     */
    private function resource(AdapterInterface $connection): Hit
    {
        $resources = $this->createStub(ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnArgument(0);
        $context = $this->createStub(Context::class);
        $context->method('getResources')->willReturn($resources);

        return new Hit($context);
    }
}

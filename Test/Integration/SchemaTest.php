<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tables db_schema.xml declares exist as declared (PLAN-I §6.2).
 */
class SchemaTest extends TestCase
{
    /**
     * @dataProvider tables
     * @param string $table
     * @param string[] $columns
     * @return void
     */
    #[DataProvider('tables')]
    public function testTableHasItsColumns(string $table, array $columns): void
    {
        $resource   = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $tableName  = $resource->getTableName($table);

        $this->assertTrue($connection->isTableExists($tableName), $table . ' does not exist.');
        $described = array_keys($connection->describeTable($tableName));
        sort($described);
        sort($columns);
        $this->assertSame($columns, $described);
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function tables(): array
    {
        return [
            'rules'      => ['mageos_redirect', [
                'redirect_id', 'request_path', 'is_wildcard', 'literal_prefix', 'target_type', 'target_path',
                'target_entity_id', 'redirect_type', 'not_found_only', 'is_active', 'expires_at', 'source',
                'sort_order', 'comment', 'created_at', 'updated_at',
            ]],
            'store link' => ['mageos_redirect_store', ['redirect_id', 'store_id']],
            'hits'       => ['mageos_redirect_hit', ['redirect_id', 'store_id', 'hits', 'last_hit_at']],
        ];
    }
}

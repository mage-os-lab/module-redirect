<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Cache;

use Magento\Framework\DataObject;
use Magento\Framework\DB\Helper as DbHelper;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollection;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollectionFactory;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Model\Cache\RewriteEntities;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The purge can only clear what this finds: a variant it misses leaves a page cached under a URL
 * that should now redirect.
 *
 * UrlRewriteCollectionFactory is generated: Infection runs this module's tests without Magento's
 * code generator and excludes this group; the unit job, inside an installation, runs it. The
 * lookups against real URL rewrites are tested by Test/Integration/Model/Cache/PagePurgeTest.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class RewriteEntitiesTest extends TestCase
{
    /**
     * The filters of each prefix query, in order.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->queries = [];
    }

    public function testAPathIsLookedUpAsCoreLooksItUpAndOnlyPageServingRewritesCount(): void
    {
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->once())
            ->method('findAllByData')
            ->with([
                UrlRewrite::REQUEST_PATH  => ['caf%C3%A9', 'caf%C3%A9/', 'café', 'café/'],
                UrlRewrite::STORE_ID      => [3],
                UrlRewrite::REDIRECT_TYPE => [0],
                UrlRewrite::ENTITY_TYPE   => ['product', 'category', 'cms-page'],
            ])
            ->willReturn([$this->rewrite('category', 4), $this->rewrite('category', 4), $this->rewrite('product', 9)]);

        $entities = $this->rewriteEntities($finder)->forPaths(['caf%C3%A9'], 3);

        $this->assertSame(
            ['category/4' => ['type' => 'category', 'id' => 4], 'product/9' => ['type' => 'product', 'id' => 9]],
            $entities
        );
    }

    public function testATrailingSlashIsLookedUpWithAndWithout(): void
    {
        $finder = $this->createMock(UrlFinderInterface::class);
        $finder->expects($this->once())
            ->method('findAllByData')
            ->with($this->callback(
                static fn (array $data): bool => $data[UrlRewrite::REQUEST_PATH] === ['women', 'women/']
            ))
            ->willReturn([]);

        $this->assertSame([], $this->rewriteEntities($finder)->forPaths(['women/'], 1));
    }

    public function testManyPathsAreLookedUpInBoundedBatches(): void
    {
        $paths = [];
        for ($i = 0; $i < 300; $i++) {
            $paths[] = 'page-' . $i;
        }
        $batches = [];
        $finder  = $this->createStub(UrlFinderInterface::class);
        $finder->method('findAllByData')->willReturnCallback(static function (array $data) use (&$batches): array {
            $batches[] = \count($data[UrlRewrite::REQUEST_PATH]);
            return [];
        });

        $this->rewriteEntities($finder)->forPaths($paths, 1);

        $this->assertSame([500, 100], $batches, '300 paths, each with and without a trailing slash.');
    }

    public function testAPrefixIsSearchedEscapedAmongPageServingRewritesOfTheStoreViews(): void
    {
        $this->rewriteEntities(null, [[$this->row(11, 'category', 3), $this->row(12, 'product', 5)]])
            ->forPrefix('old_cat/', [1, 2], 10);

        $this->assertCount(1, $this->queries);
        $this->assertSame(['like' => 'escaped(old_cat/)'], $this->queries[0][UrlRewrite::REQUEST_PATH]);
        $this->assertSame(['in' => [1, 2]], $this->queries[0][UrlRewrite::STORE_ID]);
        $this->assertSame(['eq' => 0], $this->queries[0][UrlRewrite::REDIRECT_TYPE]);
        $this->assertSame(['in' => ['product', 'category', 'cms-page']], $this->queries[0][UrlRewrite::ENTITY_TYPE]);
        $this->assertSame(['gt' => 0], $this->queries[0][UrlRewrite::URL_REWRITE_ID]);
    }

    public function testAPrefixIsReadInBatchesEachStartingAfterTheLastRowRead(): void
    {
        $full = [];
        for ($id = 1; $id <= 1000; $id++) {
            $full[] = $this->row($id, 'product', $id % 3);
        }

        $entities = $this->rewriteEntities(null, [$full, [$this->row(1500, 'category', 7)]])
            ->forPrefix('old/', [1], 10);

        $this->assertCount(2, $this->queries, 'A full batch means there may be more.');
        $this->assertSame(['gt' => 1000], $this->queries[1][UrlRewrite::URL_REWRITE_ID]);
        $this->assertSame(['product/1', 'product/2', 'product/0', 'category/7'], array_keys($entities));
    }

    public function testAPrefixStopsReadingOnceTheLimitIsReached(): void
    {
        $full = [];
        for ($id = 1; $id <= 1000; $id++) {
            $full[] = $this->row($id, 'product', $id);
        }

        $entities = $this->rewriteEntities(null, [$full, [$this->row(2000, 'product', 2000)]])
            ->forPrefix('', [1], 3);

        $this->assertSame(['product/1', 'product/2', 'product/3'], array_keys($entities));
        $this->assertCount(1, $this->queries);
    }

    public function testNoLimitOrNoStoreViewsReadsNothing(): void
    {
        $rewriteEntities = $this->rewriteEntities(null, [[$this->row(1, 'product', 1)]]);

        $this->assertSame([], $rewriteEntities->forPrefix('old/', [1], 0));
        $this->assertSame([], $rewriteEntities->forPrefix('old/', [], 10));
        $this->assertSame([], $this->queries);
    }

    /**
     * @param UrlFinderInterface|null $finder
     * @param array<int, DataObject[]> $batches The rows each prefix query returns, in order
     * @return RewriteEntities
     */
    private function rewriteEntities(?UrlFinderInterface $finder = null, array $batches = []): RewriteEntities
    {
        $factory = $this->createStub(UrlRewriteCollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use (&$batches): UrlRewriteCollection {
            $filters    = [];
            $collection = $this->createStub(UrlRewriteCollection::class);
            $collection->method('addFieldToFilter')->willReturnCallback(
                function (string $field, mixed $condition) use (&$filters, $collection): UrlRewriteCollection {
                    $filters[$field] = $condition;
                    return $collection;
                }
            );
            $collection->method('getIterator')->willReturnCallback(
                function () use (&$filters, &$batches): \ArrayIterator {
                    $this->queries[] = $filters;
                    return new \ArrayIterator(array_shift($batches) ?? []);
                }
            );

            return $collection;
        });
        $dbHelper = $this->createStub(DbHelper::class);
        $dbHelper->method('addLikeEscape')->willReturnCallback(
            static fn (string $value, array $options): string
                => $options === ['position' => 'start'] ? 'escaped(' . $value . ')' : 'unexpected options'
        );

        return new RewriteEntities($finder ?? $this->createStub(UrlFinderInterface::class), $factory, $dbHelper);
    }

    /**
     * A URL rewrite as the URL finder returns it.
     *
     * @param string $type
     * @param int $id
     * @return UrlRewrite
     */
    private function rewrite(string $type, int $id): UrlRewrite
    {
        return new UrlRewrite([UrlRewrite::ENTITY_TYPE => $type, UrlRewrite::ENTITY_ID => $id], new Json());
    }

    /**
     * A URL rewrite row as the collection returns it.
     *
     * @param int $rewriteId
     * @param string $type
     * @param int $id
     * @return DataObject
     */
    private function row(int $rewriteId, string $type, int $id): DataObject
    {
        return new DataObject([
            UrlRewrite::URL_REWRITE_ID => (string) $rewriteId,
            UrlRewrite::ENTITY_TYPE    => $type,
            UrlRewrite::ENTITY_ID      => (string) $id,
        ]);
    }
}

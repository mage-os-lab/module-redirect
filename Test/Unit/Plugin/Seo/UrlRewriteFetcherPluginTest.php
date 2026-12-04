<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Plugin\Seo;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Log\Throttle;
use MageOS\Redirect\Model\PathChecker;
use MageOS\Redirect\Plugin\Seo\UrlRewriteFetcherPlugin;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Redirected store views leave Seo's hreflang paths; a result nothing redirects is returned as it
 * came, and each store view is asked about once per call.
 */
class UrlRewriteFetcherPluginTest extends TestCase
{
    public function testARedirectedStoreViewIsRemovedFromOneEntity(): void
    {
        $plugin = $this->plugin(['1:a' => ['a'], '2:b' => []]);

        $this->assertSame(
            [2 => 'b'],
            $plugin->afterFetchForEntity($this->subject(), [1 => 'a', 2 => 'b'], 'product', 5)
        );
    }

    public function testTheAllStoreViewsEntryIsFilteredLikeAnyOther(): void
    {
        $plugin = $this->plugin(['0:a' => ['a']]);

        $result = $plugin->afterFetchForEntity($this->subject(), [0 => 'a', 2 => 'b'], 'product', 5);

        $this->assertSame([2 => 'b'], $result);
    }

    public function testAnUnredirectedResultIsReturnedUnchanged(): void
    {
        $plugin = $this->plugin([]);
        $result = [1 => 'a', 2 => 'b'];

        $this->assertSame($result, $plugin->afterFetchForCmsGroup($this->subject(), $result, 'g'));
    }

    public function testAnUnredirectedBatchKeepsEveryEntity(): void
    {
        $plugin = $this->plugin([]);
        $result = [10 => [1 => 'a'], 11 => [1 => 'c'], 12 => [2 => 'd']];

        $this->assertSame($result, $plugin->afterFetchForEntities($this->subject(), $result, 'product', [10, 11, 12]));
    }

    public function testAnEntityLeftWithNothingIsDroppedFromABatch(): void
    {
        $plugin = $this->plugin(['1:a' => ['a'], '1:c' => []]);

        $result = $plugin->afterFetchForEntities(
            $this->subject(),
            [10 => [1 => 'a'], 11 => [1 => 'c', 2 => 'x']],
            'product',
            [10, 11]
        );

        $this->assertSame([11 => [1 => 'c', 2 => 'x']], $result);
    }

    public function testEachStoreViewIsCheckedOnceAcrossAGroupBatch(): void
    {
        $checker = $this->createMock(PathChecker::class);
        $calls   = [];
        $checker->expects($this->exactly(2))->method('redirected')->willReturnCallback(
            static function (array $paths, int $storeId) use (&$calls): array {
                $calls[$storeId] = $paths;

                return $storeId === 2 ? ['y'] : [];
            }
        );

        $result = $this->pluginWith($checker)->afterFetchForCmsGroups(
            $this->subject(),
            ['g1' => [1 => 'a', 2 => 'y'], 404 => [1 => 'b', 2 => 'z']],
            ['g1', '404']
        );

        $this->assertSame([1 => ['a', 'b'], 2 => ['y', 'z']], $calls);
        $this->assertSame(['g1' => [1 => 'a'], 404 => [1 => 'b', 2 => 'z']], $result);
    }

    public function testAnEmptyResultAsksNothing(): void
    {
        $checker = $this->createMock(PathChecker::class);
        $checker->expects($this->never())->method('redirected');

        $this->assertSame([], $this->pluginWith($checker)
            ->afterFetchForEntity($this->subject(), [], 'product', 1));
    }

    public function testAnUnknownStoreIsKeptAsSeoMadeItAndNeverAskedAbout(): void
    {
        $asked   = [];
        $checker = $this->createMock(PathChecker::class);
        $checker->expects($this->exactly(2))->method('redirected')->willReturnCallback(
            static function (array $paths, int $storeId) use (&$asked): array {
                $asked[$storeId] = $paths;

                return $storeId === 1 ? ['a'] : [];
            }
        );
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'seo_orphaned_store_33',
            "MageOS_Redirect: orphaned URL rewrites for deleted store ID 33; Seo's output kept.",
            ['store_id' => 33]
        );

        $result = $this->pluginWith($checker, $throttle)->afterFetchForEntity(
            $this->subject(),
            [1 => 'a', 33 => 'a', 2 => 'b'],
            'product',
            5
        );

        $this->assertSame([33 => 'a', 2 => 'b'], $result);
        $this->assertSame([1 => ['a'], 2 => ['b']], $asked);
    }

    public function testAnUnknownStoreInABatchIsWarnedAboutOnceAcrossEntities(): void
    {
        $checker = $this->createStub(PathChecker::class);
        $checker->method('redirected')->willReturn([]);
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning');

        $this->pluginWith($checker, $throttle)->afterFetchForEntities(
            $this->subject(),
            [10 => [33 => 'a'], 11 => [33 => 'b']],
            'product',
            [10, 11]
        );
    }

    /**
     * A plugin over the given checker, in a shop whose store views have IDs 0 to 3.
     *
     * @param PathChecker $checker
     * @param Throttle|null $throttle
     * @return UrlRewriteFetcherPlugin
     */
    private function pluginWith(PathChecker $checker, ?Throttle $throttle = null): UrlRewriteFetcherPlugin
    {
        $storeManager = $this->createStub(StoreManagerInterface::class);
        // The admin store (0) counts: only getStores(true) lists it.
        $storeManager->method('getStores')->willReturnCallback(
            static fn (bool $withDefault = false): array => $withDefault
                ? [0 => 'admin', 1 => 'a', 2 => 'b', 3 => 'c']
                : [1 => 'a', 2 => 'b', 3 => 'c']
        );

        return new UrlRewriteFetcherPlugin($checker, $storeManager, $throttle ?? $this->createStub(Throttle::class));
    }

    /**
     * A plugin whose checker redirects what the map says, keyed "storeId:path" => redirected paths
     * (any other pairing is not redirected).
     *
     * @param array<string,string[]> $map
     * @return UrlRewriteFetcherPlugin
     */
    private function plugin(array $map): UrlRewriteFetcherPlugin
    {
        $checker = $this->createStub(PathChecker::class);
        $checker->method('redirected')->willReturnCallback(
            static function (array $paths, int $storeId) use ($map): array {
                $found = [];
                foreach ($paths as $path) {
                    if (($map[$storeId . ':' . $path] ?? []) !== []) {
                        $found[] = $path;
                    }
                }

                return $found;
            }
        );

        return $this->pluginWith($checker);
    }

    /**
     * The plugged class, never called.
     *
     * @return UrlRewriteFetcher
     */
    private function subject(): UrlRewriteFetcher
    {
        return $this->createStub(UrlRewriteFetcher::class);
    }
}

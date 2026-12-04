<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Cache;

use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\CacheContextFactory;
use MageOS\Redirect\Model\Cache\TagCleaner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The purge is core's `clean_cache_by_tags`, carrying a CacheContext of its own.
 *
 * CacheContextFactory is generated: Infection runs this module's tests without Magento's code
 * generator and excludes this group; the unit job, which runs inside an installation, does not. The
 * purge itself is tested against the real page cache by Test/Integration/Model/Cache/PagePurgeTest.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class TagCleanerTest extends TestCase
{
    public function testTheTagsArePurgedThroughAFreshCacheContext(): void
    {
        $shared = new CacheContext();
        $shared->registerTags(['cat_c_1']);
        $fresh   = new CacheContext();
        $factory = $this->createStub(CacheContextFactory::class);
        $factory->method('create')->willReturn($fresh);
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->once())->method('dispatch')->with(
            'clean_cache_by_tags',
            $this->callback(static fn (array $data): bool => $data['object'] === $fresh)
        );

        (new TagCleaner($factory, $events))->clean(['cat_p_5', 'cms_p_2']);

        $this->assertSame(['cat_p_5', 'cms_p_2'], $fresh->getIdentities());
        $this->assertSame(['cat_c_1'], $shared->getIdentities(), 'What others registered is not purged with it.');
    }

    public function testNoTagsDispatchNothing(): void
    {
        $factory = $this->createMock(CacheContextFactory::class);
        $factory->expects($this->never())->method('create');
        $events = $this->createMock(EventManagerInterface::class);
        $events->expects($this->never())->method('dispatch');

        (new TagCleaner($factory, $events))->clean([]);
    }
}

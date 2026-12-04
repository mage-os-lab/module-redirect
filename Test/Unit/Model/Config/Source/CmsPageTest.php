<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Source;

use Magento\Cms\Model\Page;
use Magento\Cms\Model\ResourceModel\Page\Collection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use MageOS\Redirect\Model\Config\Source\CmsPage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The CMS page select reads three columns, ordered by title, never whole pages.
 *
 * Doubles the generated CollectionFactory, so the group keeps it out of the runs that lack
 * generated classes.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class CmsPageTest extends TestCase
{
    public function testPagesAreOfferedByIdWithTitleAndIdentifierFromThreeColumns(): void
    {
        $page = $this->createStub(Page::class);
        $page->method('getId')->willReturn('7');
        $page->method('getTitle')->willReturn('About Us');
        $page->method('getIdentifier')->willReturn('about-us');

        $collection = $this->createMock(Collection::class);
        $collection->expects($this->once())
            ->method('addFieldToSelect')
            ->with(['page_id', 'title', 'identifier'])
            ->willReturnSelf();
        $collection->expects($this->once())->method('setOrder')->with('title', 'ASC')->willReturnSelf();
        $collection->method('getItems')->willReturn([$page]);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $this->assertSame(
            [['value' => 7, 'label' => 'About Us (about-us)']],
            (new CmsPage($factory))->toOptionArray()
        );
    }
}

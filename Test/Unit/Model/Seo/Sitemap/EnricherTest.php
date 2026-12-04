<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Seo\Sitemap;

use MageOS\Redirect\Model\PathChecker;
use MageOS\Redirect\Model\Seo\Sitemap\Enricher;
use MageOS\Redirect\Model\Seo\Sitemap\Filter;
use MageOS\Redirect\Model\Seo\Sitemap\Redirected;
use MageOS\Seo\Api\Sitemap\SitemapItemInterface;
use PHPUnit\Framework\TestCase;

/**
 * A redirected URL is marked once per chunk and then left out; everything else is untouched.
 */
class EnricherTest extends TestCase
{
    public function testTheChunkIsCheckedInOneCallAndOnlyRedirectedItemsAreMarked(): void
    {
        $checker = $this->createMock(PathChecker::class);
        $checker->expects($this->once())->method('redirected')
            ->with(['', 'old', 'live.html'], 3)
            ->willReturn(['old']);

        $home = $this->item('');
        $home->expects($this->never())->method('updateDataBag');
        $old = $this->item('old');
        $old->expects($this->once())->method('updateDataBag')
            ->with(Enricher::BAG_KEY, $this->isInstanceOf(Redirected::class));
        $live = $this->item('live.html');
        $live->expects($this->never())->method('updateDataBag');

        (new Enricher($checker))->enrich([$home, $old, $live], 3);
    }

    public function testNothingIsMarkedWhenNothingRedirects(): void
    {
        $checker = $this->createStub(PathChecker::class);
        $checker->method('redirected')->willReturn([]);
        $item = $this->item('old');
        $item->expects($this->never())->method('updateDataBag');

        (new Enricher($checker))->enrich([$item], 1);
    }

    public function testTheHomePageIsMarkedWhenItsEmptyPathRedirects(): void
    {
        $checker = $this->createStub(PathChecker::class);
        $checker->method('redirected')->willReturn(['']);
        $home = $this->item('');
        $home->expects($this->once())->method('updateDataBag');

        (new Enricher($checker))->enrich([$home], 1);
    }

    public function testTheFilterDropsMarkedItemsOnly(): void
    {
        $marked = $this->createStub(SitemapItemInterface::class);
        $marked->method('getDataBag')->willReturn([Enricher::BAG_KEY => new Redirected()]);
        $other = $this->createStub(SitemapItemInterface::class);
        $other->method('getDataBag')->willReturn(['robots' => new \stdClass()]);
        $plain = $this->createStub(SitemapItemInterface::class);
        $plain->method('getDataBag')->willReturn([]);

        $filter = new Filter();

        $this->assertFalse($filter->isIncluded($marked, 1));
        $this->assertTrue($filter->isIncluded($other, 1));
        $this->assertTrue($filter->isIncluded($plain, 1));
    }

    /**
     * A sitemap item double listing the given path.
     *
     * @param string $url
     * @return SitemapItemInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private function item(string $url): SitemapItemInterface
    {
        $item = $this->createMock(SitemapItemInterface::class);
        $item->method('getUrl')->willReturn($url);

        return $item;
    }
}

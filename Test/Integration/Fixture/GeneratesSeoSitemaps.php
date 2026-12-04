<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Sitemap\Model\ResourceModel\Sitemap as SitemapResource;
use Magento\Sitemap\Model\Sitemap;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Seo\Model\Config as SeoConfig;
use MageOS\Seo\Model\Config\Source\SitemapGenerator;

/**
 * Real sitemaps through MageOS_Seo's generator, written to pub/media/sitemap and read back.
 *
 * As MageOS_Seo's own integration tests do it (Test/Integration/Model/Sitemap/GeneratesSitemaps): a
 * Site Map entry for a store view, generated under that store view's frontend through core's own
 * entry point, `Sitemap::generateXml()`, which Seo's plugin hands to its generator when "MageOS SEO"
 * is the selected generator. Every file starts with the name setUpSitemaps() chose, so
 * removeGeneratedSitemaps() clears them all and nothing else.
 *
 * Helpers are protected: subclasses of an abstract test case call them.
 */
trait GeneratesSeoSitemaps
{
    /**
     * The name every sitemap file of the running test starts with.
     *
     * @var string|null
     */
    private ?string $sitemapName = null;

    /**
     * The sitemaps the running test created; generation saves them.
     *
     * @var Sitemap[]|null
     */
    private ?array $createdSitemaps = [];

    /**
     * Choose a file name no earlier run can have used.
     *
     * Short on purpose: core's `sitemap.sitemap_filename` holds 32 characters and a longer name is
     * truncated on save without an error. Name, suffix and `.xml` must fit in 32.
     *
     * @return void
     */
    protected function setUpSitemaps(): void
    {
        $this->sitemapName    = 'mageos_' . uniqid();
        $this->createdSitemaps = [];
    }

    /**
     * Delete the running test's sitemaps and every file they wrote.
     *
     * @return void
     */
    protected function removeGeneratedSitemaps(): void
    {
        $resource = Bootstrap::getObjectManager()->get(SitemapResource::class);
        foreach ($this->createdSitemaps ?? [] as $sitemap) {
            if ($sitemap->getId()) {
                $resource->delete($sitemap);
            }
        }
        $this->createdSitemaps = [];

        $pub = $this->pub();
        if (!$pub->isExist('media/sitemap')) {
            return;
        }
        foreach ($pub->read('media/sitemap') as $path) {
            if (str_starts_with(substr($path, (int) strrpos('/' . $path, '/')), (string) $this->sitemapName)) {
                $pub->delete($path);
            }
        }
    }

    /**
     * Select Seo's own generator for a store view (not the default of every installation).
     *
     * @param string $storeCode
     * @return void
     */
    protected function selectSeoGenerator(string $storeCode = 'default'): void
    {
        $this->setStoreConfig(SeoConfig::XML_SITEMAP_GENERATOR, SitemapGenerator::MAGEOS_SEO, $storeCode);
    }

    /**
     * Generate a sitemap for the store view and return its URL files, keyed by name.
     *
     * Each call makes a Site Map entry of its own, so several generations in one test do not collide.
     *
     * @param int $storeId
     * @param string $suffix At most 8 characters, e.g. `_1`
     * @return array<string,string>
     */
    protected function generateFor(int $storeId, string $suffix = ''): array
    {
        /** @var Sitemap $sitemap */
        $sitemap = Bootstrap::getObjectManager()->create(Sitemap::class);
        $sitemap->setData([
            'sitemap_filename' => $this->sitemapName . $suffix . '.xml',
            'sitemap_path'     => '/media/sitemap/',
            'store_id'         => $storeId,
        ]);
        $this->createdSitemaps[] = $sitemap;

        $emulation = Bootstrap::getObjectManager()->get(Emulation::class);
        $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $sitemap->generateXml();
        } finally {
            $emulation->stopEnvironmentEmulation();
        }

        $index = $this->pub()->readFile('media/sitemap/' . $sitemap->getSitemapFilename());
        if (!str_contains($index, '<sitemapindex')) {
            return [(string) $sitemap->getSitemapFilename() => $index];
        }

        preg_match_all('#<loc>[^<]*/([^/<]+\.xml)</loc>#', $index, $matches);
        $files = [];
        foreach ($matches[1] as $name) {
            $files[$name] = $this->pub()->readFile('media/sitemap/' . $name);
        }

        return $files;
    }

    /**
     * Every `<url>` row of the given files.
     *
     * @param array<string,string> $files
     * @return string[]
     */
    protected function urlRows(array $files): array
    {
        $rows = [];
        foreach ($files as $xml) {
            preg_match_all('#<url>.*?</url>#s', $xml, $matches);
            $rows[] = $matches[0];
        }

        return array_merge([], ...$rows);
    }

    /**
     * Every listed `<loc>`, sorted.
     *
     * @param array<string,string> $files
     * @return string[]
     */
    protected function locs(array $files): array
    {
        $locs = [];
        foreach ($this->urlRows($files) as $row) {
            preg_match('#<loc>([^<]*)</loc>#', $row, $loc);
            $locs[] = html_entity_decode($loc[1] ?? '');
        }
        sort($locs);

        return $locs;
    }

    /**
     * The listed locations that are the request path under some store's base URL.
     *
     * @param string[] $locs
     * @param string $path
     * @return string[]
     */
    protected function locsOf(array $locs, string $path): array
    {
        return array_values(array_filter(
            $locs,
            static fn (string $loc): bool => str_ends_with($loc, '/' . ltrim($path, '/'))
        ));
    }

    /**
     * Each row's `<loc>` and its alternates, hreflang => href, keyed by loc.
     *
     * @param array<string,string> $files
     * @return array<string,array<string,string>>
     */
    protected function alternatesByLoc(array $files): array
    {
        $rows = [];
        foreach ($this->urlRows($files) as $row) {
            preg_match('#<loc>([^<]*)</loc>#', $row, $loc);
            preg_match_all('#<xhtml:link rel="alternate" hreflang="([^"]+)" href="([^"]+)"/>#', $row, $links);
            $rows[html_entity_decode($loc[1] ?? '')] = array_combine(
                $links[1],
                array_map('html_entity_decode', $links[2])
            );
        }

        return $rows;
    }

    /**
     * Set a value for one store view, at store scope (the test configuration merges store values
     * when it loads, so a default-scope change never reaches a store-scope read).
     *
     * @param string $path
     * @param string $value
     * @param string $storeCode
     * @return void
     */
    protected function setStoreConfig(string $path, string $value, string $storeCode = 'default'): void
    {
        Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class)
            ->setValue($path, $value, 'store', $storeCode);
    }

    /**
     * @return WriteInterface
     */
    protected function pub(): WriteInterface
    {
        return Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::PUB);
    }

    /**
     * The default store view's ID.
     *
     * @return int
     */
    protected function defaultStoreId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getStore('default')->getId();
    }
}

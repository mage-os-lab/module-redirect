<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

/**
 * The live URL paths of catalogue and CMS entities, read as Magento resolves them: from their URL
 * rewrites, through core's UrlFinderInterface. Nothing is assumed about URL keys or suffixes.
 */
trait EntityUrls
{
    /**
     * The request path a store view serves an entity at (its own URL, not a redirect).
     *
     * @param string $entityType UrlRewrite entity type: product, category or cms-page
     * @param int $entityId
     * @param int|null $storeId Null for the default store view
     * @return string
     */
    protected function entityPath(string $entityType, int $entityId, ?int $storeId = null): string
    {
        $objectManager = Bootstrap::getObjectManager();
        $storeId     ??= (int) $objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
        $rewrite       = $objectManager->get(UrlFinderInterface::class)->findOneByData([
            UrlRewrite::ENTITY_TYPE   => $entityType,
            UrlRewrite::ENTITY_ID     => $entityId,
            UrlRewrite::STORE_ID      => $storeId,
            UrlRewrite::REDIRECT_TYPE => 0,
        ]);
        $this->assertNotNull($rewrite, \sprintf(
            'The fixture %s %d has no URL rewrite in store view %d.',
            $entityType,
            $entityId,
            $storeId
        ));

        return (string) $rewrite->getRequestPath();
    }

    /**
     * Give a category made by a core data fixture its URL rewrites in every store view that exists now.
     *
     * Core's category rewrite generator, run after a store view fixture, writes nothing for the new
     * store view (the product fixture does not have the problem: it follows its websites). Without
     * a rewrite a category has an alternate in the default store view only, and a test over its
     * alternates would see a set of one. So the rewrite the default store view has is written for
     * every other store view that has none, through core's URL persistence service.
     *
     * @param int $categoryId
     * @return void
     */
    protected function ensureCategoryRewrites(int $categoryId): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $storeManager  = $objectManager->get(StoreManagerInterface::class);
        $finder        = $objectManager->get(UrlFinderInterface::class);
        $path          = $this->entityPath('category', $categoryId);
        $rewrites      = [];
        foreach ($storeManager->getStores() as $store) {
            $has = $finder->findOneByData([
                UrlRewrite::ENTITY_TYPE   => 'category',
                UrlRewrite::ENTITY_ID     => $categoryId,
                UrlRewrite::STORE_ID      => (int) $store->getId(),
                UrlRewrite::REDIRECT_TYPE => 0,
            ]);
            if ($has === null) {
                $rewrites[] = $objectManager->create(UrlRewrite::class, ['data' => [
                    UrlRewrite::ENTITY_TYPE   => 'category',
                    UrlRewrite::ENTITY_ID     => $categoryId,
                    UrlRewrite::REQUEST_PATH  => $path,
                    UrlRewrite::TARGET_PATH   => 'catalog/category/view/id/' . $categoryId,
                    UrlRewrite::STORE_ID      => (int) $store->getId(),
                    UrlRewrite::REDIRECT_TYPE => 0,
                ]]);
            }
        }
        $objectManager->get(UrlPersistInterface::class)->replace($rewrites);
    }

    /**
     * Assert that a URL is a path on a host: it starts with the host and ends with the path.
     *
     * What lies between (`index.php/` when the store view has no URL rewrites switched on) is the
     * store view's own setting, not what a test is about.
     *
     * @param string $host With its trailing slash
     * @param string $path
     * @param string $url
     * @param string $message
     * @return void
     */
    protected function assertUrlOn(string $host, string $path, string $url, string $message = ''): void
    {
        $this->assertStringStartsWith($host, $url, $message);
        $this->assertStringEndsWith('/' . ltrim($path, '/'), $url, $message);
    }

    /**
     * The live path of a product made by a core data fixture.
     *
     * @param string $fixture
     * @param int|null $storeId
     * @return string
     */
    protected function productPath(string $fixture, ?int $storeId = null): string
    {
        return $this->entityPath('product', $this->fixtureId($fixture), $storeId);
    }

    /**
     * The ID of an entity made by a core data fixture.
     *
     * @param string $fixture
     * @return int
     */
    protected function fixtureId(string $fixture): int
    {
        return (int) DataFixtureStorageManager::getStorage()->get($fixture)->getId();
    }
}

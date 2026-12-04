<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Cache;

use Magento\Framework\DB\Helper as DbHelper;
use Magento\UrlRewrite\Controller\Adminhtml\Url\Rewrite;
use Magento\UrlRewrite\Model\ResourceModel\UrlRewriteCollectionFactory;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;

/**
 * Finds the products, categories and CMS pages served at given storefront URLs, through core's URL
 * rewrites, so their cached pages can be purged.
 *
 * Only rewrites that serve a page count (redirect type 0): a rewrite that redirects never had a
 * page cached under its URL. Only the three entity types whose pages carry an entity cache tag are
 * looked for; a custom rewrite's page has no tag to purge by.
 *
 * Reads only, through core's URL finder and core's URL rewrite collection; no SQL of its own.
 *
 * @phpstan-type Entity array{type: string, id: int}
 */
class RewriteEntities
{
    /**
     * The URL rewrite entity types whose pages carry an entity cache tag.
     */
    public const ENTITY_TYPES = [
        Rewrite::ENTITY_TYPE_PRODUCT,
        Rewrite::ENTITY_TYPE_CATEGORY,
        Rewrite::ENTITY_TYPE_CMS_PAGE,
    ];

    /**
     * Request paths per lookup, so a bulk change never builds an unbounded IN list.
     */
    private const PATHS_PER_LOOKUP = 500;

    /**
     * URL rewrites read per query while collecting a prefix's entities.
     */
    private const ROWS_PER_QUERY = 1000;

    /**
     * @param UrlFinderInterface $urlFinder
     * @param UrlRewriteCollectionFactory $collectionFactory
     * @param DbHelper $dbHelper
     */
    public function __construct(
        private readonly UrlFinderInterface $urlFinder,
        private readonly UrlRewriteCollectionFactory $collectionFactory,
        private readonly DbHelper $dbHelper
    ) {
    }

    /**
     * The entities whose pages are served at the exact paths in a store view.
     *
     * Each path is also looked up URL-decoded and with a trailing slash, as core's own lookup
     * (DbStorage) tries them: a rule `women` covers a category stored as `women/`.
     *
     * @param string[] $paths Request paths without a leading slash or a query
     * @param int $storeId A store view (never 0)
     * @return array<string, mixed[]> Keyed `type/id`
     * @phpstan-return array<string, Entity>
     */
    public function forPaths(array $paths, int $storeId): array
    {
        $variants = [];
        foreach ($paths as $path) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a URL path, decoded to match how core stores it
            foreach ([$path, rawurldecode($path)] as $variant) {
                $trimmed    = rtrim($variant, '/');
                $variants[] = $trimmed;
                $variants[] = $trimmed . '/';
            }
        }

        $entities = [];
        foreach (array_chunk(array_values(array_unique($variants)), self::PATHS_PER_LOOKUP) as $chunk) {
            $rewrites = $this->urlFinder->findAllByData([
                UrlRewrite::REQUEST_PATH  => $chunk,
                UrlRewrite::STORE_ID      => [$storeId],
                UrlRewrite::REDIRECT_TYPE => [0],
                UrlRewrite::ENTITY_TYPE   => self::ENTITY_TYPES,
            ]);
            foreach ($rewrites as $rewrite) {
                $this->add($entities, (string) $rewrite->getEntityType(), (int) $rewrite->getEntityId());
            }
        }

        return $entities;
    }

    /**
     * The entities whose pages are served at URLs starting with a prefix in the store views, at most
     * $limit of them.
     *
     * A pattern's literal prefix is what can be searched for; the rest of the pattern is not
     * checked, so this may name a few more entities than the pattern covers (a purge too many is
     * harmless). Rewrites are read in batches until $limit entities are found or none are left.
     *
     * @param string $prefix The text before a pattern's first `*`; '' for a pattern starting with one
     * @param int[] $storeIds Store views (never 0)
     * @param int $limit
     * @return array<string, mixed[]> Keyed `type/id`
     * @phpstan-return array<string, Entity>
     */
    public function forPrefix(string $prefix, array $storeIds, int $limit): array
    {
        $entities = [];
        if ($limit < 1 || $storeIds === []) {
            return $entities;
        }
        $afterId = 0;
        do {
            $collection = $this->collectionFactory->create();
            // The array form keeps the ID column, which the next batch starts after.
            $collection->addFieldToSelect([UrlRewrite::ENTITY_TYPE, UrlRewrite::ENTITY_ID]);
            $collection->addFieldToFilter(
                UrlRewrite::REQUEST_PATH,
                ['like' => $this->dbHelper->addLikeEscape($prefix, ['position' => 'start'])]
            );
            $collection->addFieldToFilter(UrlRewrite::STORE_ID, ['in' => $storeIds]);
            $collection->addFieldToFilter(UrlRewrite::REDIRECT_TYPE, ['eq' => 0]);
            $collection->addFieldToFilter(UrlRewrite::ENTITY_TYPE, ['in' => self::ENTITY_TYPES]);
            // Keyset batches: an ID filter rather than page numbers, so a batch needs no total count
            // to know where to stop and never depends on how the collection treats a page number
            // (2.4.7-p10's getCurPage() doesn't clamp one; the page is always 1 here).
            $collection->addFieldToFilter(UrlRewrite::URL_REWRITE_ID, ['gt' => $afterId]);
            $collection->setOrder(UrlRewrite::URL_REWRITE_ID, 'ASC');
            $collection->setPageSize(self::ROWS_PER_QUERY);
            $collection->setCurPage(1);

            $rows = 0;
            foreach ($collection as $rewrite) {
                $rows++;
                $afterId = (int) $rewrite->getData(UrlRewrite::URL_REWRITE_ID);
                $type    = (string) $rewrite->getData(UrlRewrite::ENTITY_TYPE);
                $this->add($entities, $type, (int) $rewrite->getData(UrlRewrite::ENTITY_ID));
                if (\count($entities) >= $limit) {
                    return $entities;
                }
            }
        } while ($rows === self::ROWS_PER_QUERY);

        return $entities;
    }

    /**
     * Add an entity once.
     *
     * @param mixed[] $entities
     * @param string $type
     * @param int $id
     * @phpstan-param array<string, Entity> $entities
     * @return void
     */
    private function add(array &$entities, string $type, int $id): void
    {
        $entities[$type . '/' . $id] = ['type' => $type, 'id' => $id];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Magento\Store\Model\Store;

/**
 * Category name paths, in the form core's product import uses, for the CSV `target` cell.
 *
 * A path lists the category names from below the tree root, starting with the store root category's
 * name: `Default Category/Men/Shirts`. A `/` inside a name is written `\/`. Names are the admin's
 * (store 0) ones, and paths are compared ignoring letter case. This is what
 * `Magento\CatalogImportExport\Model\Import\Product\CategoryProcessor` reads and writes, minus its
 * habit of creating what it doesn't find: this class only reads.
 *
 * Two categories can have the same path, so a path answers with a list of IDs; the importer refuses
 * a path that names more than one, and the exporter writes an ID for such a category.
 *
 * Every category's path needs the names of all its ancestors, so the whole tree is read, once, through
 * the category collection, the first time a path or an ID is asked for. The read is kept for the rest of
 * the run and dropped at the start of the next: the import entity (its check and its write step) and the
 * export entity call _resetState() first thing, and the framework calls it after each request, so a
 * long-lived worker or queue consumer never serves a tree from before a category was renamed or moved.
 */
class CategoryPaths implements ResetAfterRequestInterface
{
    private const DELIMITER = '/';

    /**
     * Category IDs by lower-cased path, in the order the collection gave them.
     *
     * @var array<string, int[]>|null
     */
    private ?array $idsByPath = null;

    /**
     * Each category's path as written (quoted, original case), by category ID. A category with no path
     * (the tree root) has no entry.
     *
     * @var array<int, string>
     */
    private array $pathsById = [];

    /**
     * @param CollectionFactory $categoryCollectionFactory
     */
    public function __construct(
        private readonly CollectionFactory $categoryCollectionFactory
    ) {
    }

    /**
     * The IDs of the categories that have this name path; empty when none does.
     *
     * @param string $path As written in the file, `\/` for a `/` inside a name
     * @return int[]
     */
    public function idsFor(string $path): array
    {
        $this->load();

        return $this->idsByPath[mb_strtolower($path)] ?? [];
    }

    /**
     * A category's name path, in the form a file reads back; null for one with no path.
     *
     * The tree root, and any ID that is not a category, have none.
     *
     * @param int $categoryId
     * @return string|null
     */
    public function pathOf(int $categoryId): ?string
    {
        $this->load();

        return $this->pathsById[$categoryId] ?? null;
    }

    /**
     * Forget the tree, so the next request reads it again.
     *
     * @return void
     */
    public function _resetState(): void // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- framework interface
    {
        $this->idsByPath = null;
        $this->pathsById = [];
    }

    /**
     * Read every category's name and build the paths, as core's category processor does.
     *
     * @return void
     */
    private function load(): void
    {
        if ($this->idsByPath !== null) {
            return;
        }
        // Built locally and assigned after the loop: a collection that throws part-way must leave nothing
        // cached, or every path would read as "no category has that name path" for the rest of the run.
        $idsByPath = [];
        $pathsById = [];

        $collection = $this->categoryCollectionFactory->create();
        $collection->addAttributeToSelect('name');
        $collection->setStoreId(Store::DEFAULT_STORE_ID);
        foreach ($collection as $category) {
            $structure = explode(self::DELIMITER, (string) $category->getPath());
            $size      = \count($structure);
            if ($size < 2) {
                continue;
            }
            $names = [];
            for ($i = 1; $i < $size; $i++) {
                $name    = $collection->getItemById((int) $structure[$i])?->getName();
                $names[] = $name === null ? '' : str_replace(self::DELIMITER, '\\' . self::DELIMITER, (string) $name);
            }
            $path       = implode(self::DELIMITER, $names);
            $categoryId = (int) $category->getId();

            $pathsById[$categoryId]                 = $path;
            $idsByPath[mb_strtolower($path)][] = $categoryId;
        }
        $this->pathsById = $pathsById;
        $this->idsByPath = $idsByPath;
    }
}

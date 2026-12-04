<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\CatalogImportExport\Model\Import\Product as ProductImport;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\Source\Csv;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §7 AC-25 (third way): core's product import with the Delete behaviour creates the automatic
 * rules for the deleted products' URLs.
 *
 * The CSV is written under `var/` by the test and removed afterwards.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac25ImportDeleteTest extends AutomaticTestCase
{
    /**
     * Relative paths (to the Magento root) of the CSV files this test wrote.
     *
     * @var string[]|null
     */
    private ?array $files = [];

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $directory = Bootstrap::getObjectManager()->get(Filesystem::class)->getDirectoryWrite(DirectoryList::ROOT);
        foreach ($this->files ?? [] as $file) {
            if ($directory->isFile($file)) {
                $directory->delete($file);
            }
        }
        $this->files = [];
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testAnImportDeleteMakesTheRules(): void
    {
        $this->categoryPathRewrites(true);
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $first    = $this->product('one', ['category_ids' => [(int) $category->getId()]]);
        $second   = $this->product('two', ['category_ids' => [(int) $category->getId()]]);
        $ownPaths = [
            $this->entityPath('product', (int) $first->getId()),
            $this->entityPath('product', (int) $second->getId()),
        ];
        $categoryPaths = [
            $this->categoryPathOf((int) $first->getId(), (int) $category->getId()),
            $this->categoryPathOf((int) $second->getId(), (int) $category->getId()),
        ];
        $this->assertNotContains(null, $categoryPaths, 'Core stored category-path rewrites.');

        $this->importDelete([(string) $first->getSku(), (string) $second->getSku()]);

        // An import deletes the products' category links before the event, so a product's own URL has
        // no category to aim at and targets the store's root category (no page: the configured
        // fallback answers). A category-path URL still names its category.
        foreach ($ownPaths as $path) {
            $this->assertAutoRowFor($path, $this->defaultStoreViewId(), $this->rootCategoryId());
        }
        foreach ($categoryPaths as $path) {
            $this->assertAutoRowFor((string) $path, $this->defaultStoreViewId(), (int) $category->getId());
        }
    }

    /**
     * Run core's product import, Delete behaviour, over these SKUs.
     *
     * @param string[] $skus
     * @return void
     */
    private function importDelete(array $skus): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $directory     = $objectManager->get(Filesystem::class)->getDirectoryWrite(DirectoryList::ROOT);
        $file          = 'var/' . $this->keyBase() . '-delete.csv';
        $directory->writeFile($file, "sku\n" . implode("\n", $skus) . "\n");
        $this->files[] = $file;

        $source = $objectManager->create(Csv::class, ['file' => $file, 'directory' => $directory]);
        /** @var ProductImport $import */
        $import = $objectManager->create(ProductImport::class);
        $import->setParameters(['behavior' => Import::BEHAVIOR_DELETE, 'entity' => 'catalog_product'])
            ->setSource($source);
        $errors = $import->validateData();
        $this->assertSame(0, $errors->getErrorsCount(), 'The delete file is valid.');
        $this->assertTrue($import->importData(), 'The import ran.');
    }
}

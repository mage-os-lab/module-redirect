<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticTestCase;

/**
 * PLAN-I §7 AC-26, first half: `CategoryChooser` (§6.8). The URL's own category when stored and
 * active; else the deepest active category the product is assigned to under the store view's root;
 * ties to the lowest position, then the lowest ID.
 *
 * Asked through option B (a disabled product's URL, nothing stored) at the matcher's not-found stage,
 * which is where the chooser is observable without a request; no test makes a second request.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac26CategoryChooserTest extends AutomaticTestCase
{
    /**
     * @return void
     */
    public function testTheUrlsOwnCategoryWinsOverADeeperOne(): void
    {
        $this->categoryPathRewrites(true);
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $categoryB = $this->category('b', (int) $categoryA->getId());
        $product   = $this->disabledIn([$categoryA, $categoryB]);
        $path      = $this->categoryPathOf((int) $product->getId(), (int) $categoryA->getId());
        $this->assertNotNull($path, 'Core stored a category-path rewrite for A.');

        $this->assertChosen((int) $categoryA->getId(), (string) $path);
    }

    /**
     * @return void
     */
    public function testWithoutAnActiveOwnCategoryTheDeepestActiveCategoryWins(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $categoryB = $this->category('b', (int) $categoryA->getId());
        $categoryC = $this->category('c', (int) $categoryB->getId());
        $product   = $this->disabledIn([$categoryA, $categoryB, $categoryC]);

        $this->assertChosen((int) $categoryC->getId(), $this->entityPath('product', (int) $product->getId()));
    }

    /**
     * @return void
     */
    public function testAnInactiveCategoryIsSkippedForTheNextDeepest(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $categoryB = $this->category('b', (int) $categoryA->getId());
        $categoryC = $this->category('c', (int) $categoryB->getId(), false);
        $product   = $this->disabledIn([$categoryA, $categoryB, $categoryC]);

        $this->assertChosen((int) $categoryB->getId(), $this->entityPath('product', (int) $product->getId()));
    }

    /**
     * Two categories at the same depth: the lower position wins, though it has the higher ID.
     *
     * @return void
     */
    public function testATieGoesToTheLowestPosition(): void
    {
        $this->automatic('disabled_products', '1');
        $first   = $this->category('first', null, true, 5);
        $second  = $this->category('second', null, true, 1);
        $product = $this->disabledIn([$first, $second]);
        $this->assertGreaterThan(
            (int) $first->getId(),
            (int) $second->getId(),
            'The fixture: higher ID, lower position.'
        );
        $this->assertSame(
            [5, 1],
            [$this->storedPosition((int) $first->getId()), $this->storedPosition((int) $second->getId())],
            'The fixture: core kept the positions asked for.'
        );

        $this->assertChosen((int) $second->getId(), $this->entityPath('product', (int) $product->getId()));
    }

    /**
     * Same depth, same position: the lower ID wins.
     *
     * @return void
     */
    public function testATieInPositionGoesToTheLowestId(): void
    {
        $this->automatic('disabled_products', '1');
        $first   = $this->category('first', null, true, 3);
        $second  = $this->category('second', null, true, 3);
        $product = $this->disabledIn([$second, $first]);

        $this->assertChosen((int) $first->getId(), $this->entityPath('product', (int) $product->getId()));
    }

    /**
     * A deeper category in another root category's tree is not one of the store view's.
     *
     * @return void
     */
    public function testOnlyCategoriesUnderTheStoreViewsRootCount(): void
    {
        $this->automatic('disabled_products', '1');
        $ours     = $this->category('ours');
        $otherTop = $this->category('other-root', 1);
        $otherMid = $this->category('other-mid', (int) $otherTop->getId());
        // Saved at the default store view's scope on purpose, as a REST save at a store code is: that is
        // what gives a category outside the store view's root a URL in the store view. At All Store Views
        // core writes none, and the chooser would never see this category.
        $otherLow = $this->category(
            'other-low',
            (int) $otherMid->getId(),
            true,
            null,
            $this->defaultStoreViewId()
        );
        $this->assertTrue(
            $this->hasCategoryRewrite((int) $otherLow->getId(), $this->defaultStoreViewId()),
            'Precondition: the foreign-tree category has a URL in the default store view.'
        );
        $product = $this->disabledIn([$ours, $otherLow]);

        $this->assertChosen((int) $ours->getId(), $this->entityPath('product', (int) $product->getId()));
    }

    /**
     * Option B answers a disabled product's URL without storing any rule (§6.8: "Nothing is stored").
     *
     * @return void
     */
    public function testOptionBStoresNothing(): void
    {
        $this->automatic('disabled_products', '1');
        $categoryA = $this->category('a');
        $product   = $this->disabledIn([$categoryA]);

        $this->assertChosen((int) $categoryA->getId(), $this->entityPath('product', (int) $product->getId()));
        $this->assertNoAutoRows('Option B stores no rule.');
    }

    /**
     * An option B redirect whose only category is inactive uses the fallback.
     *
     * @return void
     */
    public function testOptionBWithNoActiveCategoryUsesTheFallback(): void
    {
        $this->automatic('disabled_products', '1');
        $this->automatic('fallback', 'url');
        $this->automatic('fallback_url', $this->prefix . 'landing');
        $categoryA = $this->category('a', null, false);
        $product   = $this->disabledIn([$categoryA]);

        $result = $this->match(
            $this->entityPath('product', (int) $product->getId()),
            '',
            $this->defaultStoreViewId(),
            RedirectMatcherInterface::STAGE_NOT_FOUND
        );

        $this->assertNotNull($result, 'The fallback answers.');
        $this->assertSame($this->baseLinkUrl() . $this->prefix . 'landing', $result->getLocation());
    }

    /**
     * A category's stored position, read back through the repository.
     *
     * @param int $categoryId
     * @return int
     */
    private function storedPosition(int $categoryId): int
    {
        return (int) \Magento\TestFramework\Helper\Bootstrap::getObjectManager()
            ->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class)
            ->get($categoryId)
            ->getPosition();
    }

    /**
     * A disabled product assigned to categories.
     *
     * @param \Magento\Catalog\Api\Data\CategoryInterface[] $categories
     * @return \Magento\Catalog\Model\Product
     */
    private function disabledIn(array $categories): \Magento\Catalog\Model\Product
    {
        return $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => array_map(static fn ($category): int => (int) $category->getId(), $categories),
        ]);
    }

    /**
     * Assert that the matcher's not-found stage sends the path to a category.
     *
     * @param int $categoryId
     * @param string $path
     * @return void
     */
    private function assertChosen(int $categoryId, string $path): void
    {
        $result = $this->match(
            $path,
            '',
            $this->defaultStoreViewId(),
            RedirectMatcherInterface::STAGE_NOT_FOUND
        );

        $this->assertNotNull($result, 'Option B answers for ' . $path);
        $this->assertSame(301, $result->getStatusCode());
        $this->assertLocationIsCategory($categoryId, $result->getLocation());
    }
}

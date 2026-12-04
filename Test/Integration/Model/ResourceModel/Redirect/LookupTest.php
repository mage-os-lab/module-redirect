<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\ResourceModel\Redirect;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Test\Fixture\Category as CategoryFixture;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use PHPUnit\Framework\TestCase;

/**
 * Every read the matcher and the sitemap check make, against real rows (PLAN-I §6.4, §6.10).
 *
 * Rules are saved through the repository, as any rule is. Database isolation rolls them back, and
 * the fixtures with them; the assertions that no rule exists rely on a clean sandbox, so a test
 * that leaves rules behind makes them fail loudly rather than pass by luck.
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 */
class LookupTest extends TestCase
{
    /**
     * @var Lookup|null
     */
    private ?Lookup $lookup = null;

    /**
     * @var int|null
     */
    private ?int $storeId = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->lookup  = $objectManager->get(Lookup::class);
        $this->storeId = (int) $objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();
    }

    /**
     * @return void
     */
    public function testExactRulesAreFoundByCandidateStageStoreAndState(): void
    {
        $own      = $this->saveRule('lookup-own', [$this->storeId]);
        $all      = $this->saveRule('lookup-all', [0]);
        $notFound = $this->saveRule('lookup-not-found', [$this->storeId], notFoundOnly: true);
        $this->saveRule('lookup-inactive', [$this->storeId], active: false);
        $this->saveRule('lookup-pattern/*', [$this->storeId]);
        $candidates = ['LOOKUP-OWN', 'lookup-all', 'lookup-not-found', 'lookup-inactive', 'lookup-pattern/*'];

        $always = $this->lookup->findExact($candidates, $this->storeId, false);

        $this->assertEqualsCanonicalizing(
            [[$own, 'lookup-own', $this->storeId], [$all, 'lookup-all', 0]],
            array_map(
                static fn (array $row): array => [$row['redirect_id'], $row['request_path'], $row['store_id']],
                $always
            ),
            'Case-insensitive through the collation; active, exact, always-apply rules of the store view or all.'
        );
        $this->assertSame(
            [$notFound],
            array_column($this->lookup->findExact($candidates, $this->storeId, true), 'redirect_id')
        );
        $this->assertSame([], $this->lookup->findExact([], $this->storeId, false));
    }

    /**
     * @return void
     */
    public function testARowCarriesWhatAMatchNeedsTyped(): void
    {
        $id = $this->saveRule('lookup-typed', [$this->storeId], target: 'lookup-target', redirectType: 302);

        $this->assertSame(
            [[
                'redirect_id'      => $id,
                'request_path'     => 'lookup-typed',
                'target_type'      => 'url',
                'target_path'      => 'lookup-target',
                'target_entity_id' => null,
                'redirect_type'    => 302,
                'source'           => 'manual',
                'sort_order'       => 0,
                'store_id'         => $this->storeId,
            ]],
            $this->lookup->findExact(['lookup-typed'], $this->storeId, false)
        );
    }

    /**
     * A rule linked to the store view and to all store views comes back once per link; the
     * matcher keeps the store view's.
     *
     * @return void
     */
    public function testARuleComesBackOncePerStoreLink(): void
    {
        $id = $this->saveRule('lookup-both', [0, $this->storeId]);

        $rows = $this->lookup->findExact(['lookup-both'], $this->storeId, false);

        $this->assertSame([$id, $id], array_column($rows, 'redirect_id'));
        $this->assertEqualsCanonicalizing([0, $this->storeId], array_column($rows, 'store_id'));
    }

    /**
     * @return void
     */
    public function testPatternsAreFoundByStageStoreAndState(): void
    {
        $this->assertSame([], $this->lookup->findPatterns($this->storeId, false), 'Precondition: no rules.');
        $pattern = $this->saveRule('lookup-cat/*', [$this->storeId], target: 'new-cat/$1');
        $this->saveRule('lookup-old/*', [$this->storeId], active: false);
        $this->saveRule('lookup-404/*', [0], notFoundOnly: true);
        $this->saveRule('lookup-exact', [$this->storeId]);

        $this->assertSame([$pattern], array_column($this->lookup->findPatterns($this->storeId, false), 'redirect_id'));
        $notFound = $this->lookup->findPatterns($this->storeId, true);
        $this->assertSame(['lookup-404/*'], array_column($notFound, 'request_path'));
    }

    /**
     * @return void
     */
    public function testWhetherAStoreViewHasExactRulesForAStage(): void
    {
        $this->assertFalse($this->lookup->hasExactRules($this->storeId, false), 'Precondition: no rules.');
        $this->saveRule('lookup-inactive', [$this->storeId], active: false);
        $this->saveRule('lookup-pattern/*', [$this->storeId]);
        $this->saveRule('lookup-not-found', [$this->storeId], notFoundOnly: true);
        $this->assertFalse($this->lookup->hasExactRules($this->storeId, false));
        $this->assertTrue($this->lookup->hasExactRules($this->storeId, true));

        $this->saveRule('lookup-all', [0]);
        $this->assertTrue($this->lookup->hasExactRules($this->storeId, false));
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, ['url_key' => 'mageos-redirect-live'], 'live')]
    #[DataFixture(ProductFixture::class, ['url_key' => 'mageos-redirect-off', 'status' => 2], 'disabled')]
    public function testAProductResolvesWhenEnabled(): void
    {
        $this->assertSame(
            'mageos-redirect-live.html',
            $this->lookup->findEntityPath('product', (int) $this->product('live')->getId(), $this->storeId)
        );
        $this->assertNull(
            $this->lookup->findEntityPath('product', (int) $this->product('disabled')->getId(), $this->storeId)
        );
        $this->assertNull($this->lookup->findEntityPath('product', 999999999, $this->storeId));
    }

    /**
     * @return void
     */
    #[DataFixture(CategoryFixture::class, ['url_key' => 'mageos-redirect-active'], 'active')]
    #[DataFixture(CategoryFixture::class, ['url_key' => 'mageos-redirect-inactive', 'is_active' => false], 'inactive')]
    public function testACategoryResolvesWhenActive(): void
    {
        $this->assertSame(
            'mageos-redirect-active.html',
            $this->lookup->findEntityPath('category', (int) $this->category('active')->getId(), $this->storeId)
        );
        $this->assertNull(
            $this->lookup->findEntityPath('category', (int) $this->category('inactive')->getId(), $this->storeId)
        );
    }

    /**
     * @return void
     */
    public function testACmsPageResolvesWhenActiveInTheStoreView(): void
    {
        $active   = $this->savePage('mageos-redirect-active-page', true);
        $inactive = $this->savePage('mageos-redirect-inactive-page', false);

        $this->assertSame(
            'mageos-redirect-active-page',
            $this->lookup->findEntityPath('cms_page', $active, $this->storeId)
        );
        $this->assertNull($this->lookup->findEntityPath('cms_page', $inactive, $this->storeId));
    }

    /**
     * @return void
     */
    public function testOnlyEntityTargetTypesResolve(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->lookup->findEntityPath('url', 1, $this->storeId);
    }

    /**
     * Save a URL rule through the repository.
     *
     * @param string $path
     * @param int[] $storeIds
     * @param bool $notFoundOnly
     * @param bool $active
     * @param string $target
     * @param int $redirectType
     * @return int The rule ID
     */
    private function saveRule(
        string $path,
        array $storeIds,
        bool $notFoundOnly = false,
        bool $active = true,
        string $target = 'lookup-target',
        int $redirectType = 301
    ): int {
        $objectManager = Bootstrap::getObjectManager();
        /** @var RedirectInterface $rule */
        $rule = $objectManager->create(RedirectInterface::class);
        $rule->setRequestPath($path)
            ->setTargetType(RedirectInterface::TARGET_TYPE_URL)
            ->setTargetPath($target)
            ->setRedirectType($redirectType)
            ->setNotFoundOnly($notFoundOnly)
            ->setIsActive($active)
            ->setSource(RedirectInterface::SOURCE_MANUAL)
            ->setStoreIds($storeIds);

        return (int) $objectManager->get(RedirectRepositoryInterface::class)->save($rule)->getRedirectId();
    }

    /**
     * Save a CMS page for all store views.
     *
     * @param string $identifier
     * @param bool $active
     * @return int
     */
    private function savePage(string $identifier, bool $active): int
    {
        $objectManager = Bootstrap::getObjectManager();
        /** @var PageInterface&\Magento\Cms\Model\Page $page */
        $page = $objectManager->create(PageInterface::class);
        $page->setIdentifier($identifier)->setTitle($identifier)->setIsActive($active)->setPageLayout('1column');
        $page->setData('store_id', [0]);

        return (int) $objectManager->get(PageRepositoryInterface::class)->save($page)->getId();
    }

    /**
     * @param string $name
     * @return ProductInterface
     */
    private function product(string $name): ProductInterface
    {
        return DataFixtureStorageManager::getStorage()->get($name);
    }

    /**
     * @param string $name
     * @return CategoryInterface
     */
    private function category(string $name): CategoryInterface
    {
        return DataFixtureStorageManager::getStorage()->get($name);
    }
}

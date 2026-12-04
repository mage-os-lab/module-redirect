<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-3: a not-found-only rule doesn't fire when the page exists, and fires for an unknown
 * path, a disabled product's URL (rewrite still present) and an inactive CMS page. (L)
 *
 * Each not-found case is first requested without the rule, to show Magento answers it with a 404:
 * the redirect is then the not-found handler's, not the router's.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac03NotFoundOnlyTest extends StorefrontTestCase
{
    use EntityUrls;

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testItDoesNotFireOverALiveProductPage(): void
    {
        $path = $this->productPath('product');
        $this->notFoundOnlyRule($path);

        $response = $this->send($path);

        $this->assertNotRedirected($response, 200);
        $this->assertStringContainsString(
            (string) DataFixtureStorageManager::getStorage()->get('product')->getName(),
            (string) $response->getBody()
        );
    }

    /**
     * @return void
     */
    public function testItDoesNotFireOverAnActiveCmsPage(): void
    {
        $page = $this->cmsPage($this->prefix . 'live-page');
        $this->notFoundOnlyRule($page->getIdentifier());

        $response = $this->send($page->getIdentifier());

        $this->assertNotRedirected($response, 200);
        $this->assertStringContainsString((string) $page->getTitle(), (string) $response->getBody());
    }

    /**
     * @dataProvider readMethods
     * @param string $method
     * @return void
     */
    #[DataProvider('readMethods')]
    public function testAnUnknownPathWithoutTheRuleIsNotFound(string $method): void
    {
        $this->assertNotRedirected($this->send($this->prefix . 'never-existed', $method), 404);
    }

    /**
     * @dataProvider readMethods
     * @param string $method
     * @return void
     */
    #[DataProvider('readMethods')]
    public function testItFiresForAnUnknownPath(string $method): void
    {
        $path = $this->prefix . 'never-existed';
        $this->notFoundOnlyRule($path);

        $this->assertRedirectsTo($this->send($path, $method), 301, $this->target());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function readMethods(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD']];
    }

    /**
     * The product is disabled, its URL rewrite is still there (status never removes it), and Magento
     * answers its URL with a 404 from the product controller.
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, ['status' => Status::STATUS_DISABLED], 'product')]
    public function testADisabledProductsUrlWithoutTheRuleIsNotFound(): void
    {
        $this->assertNotRedirected($this->send($this->productPath('product')), 404);
    }

    /**
     * @return void
     */
    #[DataFixture(ProductFixture::class, ['status' => Status::STATUS_DISABLED], 'product')]
    public function testItFiresForADisabledProductsUrl(): void
    {
        $path = $this->productPath('product');
        $this->notFoundOnlyRule($path);

        $this->assertRedirectsTo($this->send($path), 301, $this->target());
    }

    /**
     * @return void
     */
    public function testAnInactiveCmsPageWithoutTheRuleIsNotFound(): void
    {
        $page = $this->cmsPage($this->prefix . 'inactive-page', false);

        $this->assertNotRedirected($this->send($page->getIdentifier()), 404);
    }

    /**
     * @return void
     */
    public function testItFiresForAnInactiveCmsPage(): void
    {
        $page = $this->cmsPage($this->prefix . 'inactive-page', false);
        $this->notFoundOnlyRule($page->getIdentifier());

        $this->assertRedirectsTo($this->send($page->getIdentifier()), 301, $this->target());
    }

    /**
     * A not-found-only 301 to this test's target.
     *
     * @param string $path
     * @return void
     */
    private function notFoundOnlyRule(string $path): void
    {
        $this->rule([
            'request_path'   => $path,
            'target_path'    => $this->prefix . 'target',
            'not_found_only' => true,
        ]);
    }

    /**
     * Where the rules send the visitor.
     *
     * @return string
     */
    private function target(): string
    {
        return $this->baseLinkUrl() . $this->prefix . 'target';
    }
}

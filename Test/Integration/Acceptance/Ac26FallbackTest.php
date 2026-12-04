<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\App\Response\Http as HttpResponse;
use MageOS\Redirect\Test\Integration\Fixture\AutomaticStorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-26, second half: an automatic redirect whose category is later disabled (or gone) uses
 * the fallback (§6.8, last bullet) — the home page (the default), the 410 page, a plain 404, or the
 * custom URL (empty: plain 404) — and the home page when nothing is configured.
 *
 * The rule is made by deleting a product; the category is then disabled; the removed URL is
 * requested once.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac26FallbackTest extends AutomaticStorefrontTestCase
{
    /**
     * @dataProvider fallbacks
     * @param string|null $fallback Null: nothing configured
     * @param string|null $fallbackUrl
     * @param string $expected home, 410, 404 or url
     * @return void
     */
    #[DataProvider('fallbacks')]
    public function testADisabledCategoryUsesTheConfiguredFallback(
        ?string $fallback,
        ?string $fallbackUrl,
        string $expected
    ): void {
        $path = $this->removedUrlWithDisabledCategory();
        if ($fallback !== null) {
            $this->automatic('fallback', $fallback);
        }
        if ($fallbackUrl !== null) {
            $this->automatic('fallback_url', str_replace('{p}', $this->prefix, $fallbackUrl));
        }

        $response = $this->send($path);

        $this->assertFallback($expected, $response);
    }

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}>
     */
    public static function fallbacks(): array
    {
        return [
            'nothing configured: home'      => [null, null, 'home'],
            'home'                          => ['home', null, 'home'],
            '410'                           => ['410', null, '410'],
            'plain 404'                     => ['404', null, '404'],
            'custom URL'                    => ['url', '{p}landing', 'url'],
            'custom URL, empty: plain 404'  => ['url', '', '404'],
        ];
    }

    /**
     * A category deleted outright is "gone": the home page, the default.
     *
     * @return void
     */
    public function testADeletedCategoryUsesTheFallback(): void
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());
        $this->deleteProductModel((int) $product->getId());
        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->asSecureArea(function () use ($category): void {
            $this->_objectManager->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class)
                ->deleteByIdentifier((int) $category->getId());
        });

        $this->assertFallback('home', $this->send($path));
    }

    /**
     * The loop guard covers the fallback: a custom fallback URL that is the removed URL itself would
     * redirect the URL to itself, so the rule is skipped and, with no other rule, Magento's own 404
     * answers. The "custom URL" case above is the control: a fallback to another URL is followed.
     *
     * @return void
     */
    public function testACustomFallbackThatIsTheRemovedUrlItselfIsNotFollowed(): void
    {
        $path = $this->removedUrlWithDisabledCategory();
        $this->automatic('fallback', 'url');
        $this->automatic('fallback_url', $path);

        $this->assertNotRedirected($this->send($path), 404);
    }

    /**
     * The same for the disabled-product redirect: its only category is inactive, so the fallback
     * answers, and a custom fallback URL that is the product's own URL is not followed.
     *
     * @return void
     */
    public function testADisabledProductsCustomFallbackThatIsItsOwnUrlIsNotFollowed(): void
    {
        $this->automatic('disabled_products', '1');
        $category = $this->category('a', null, false);
        $product  = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $category->getId()],
        ]);
        $path = $this->entityPath('product', (int) $product->getId());
        $this->automatic('fallback', 'url');
        $this->automatic('fallback_url', $path);

        $this->assertNotRedirected($this->send($path), 404);
    }

    /**
     * Delete a product so the module makes its rule, then disable the rule's category.
     *
     * @return string The removed product's path
     */
    private function removedUrlWithDisabledCategory(): string
    {
        $this->automatic('removed_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', ['category_ids' => [(int) $category->getId()]]);
        $path     = $this->entityPath('product', (int) $product->getId());
        $this->deleteProductModel((int) $product->getId());
        $this->assertAutoRowFor($path, $this->defaultStoreViewId(), (int) $category->getId());
        $this->setCategoryActive((int) $category->getId(), false);

        return $path;
    }

    /**
     * @param string $expected home, 410, 404 or url
     * @param HttpResponse $response
     * @return void
     */
    private function assertFallback(string $expected, HttpResponse $response): void
    {
        switch ($expected) {
            case 'home':
                $this->assertRedirectsTo($response, 301, $this->baseLinkUrl());
                break;
            case 'url':
                $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'landing');
                break;
            case '410':
                $this->assertNotRedirected($response, 410);
                break;
            default:
                $this->assertNotRedirected($response, 404);
        }
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Automatic;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\MatchResult;

/**
 * Redirects a disabled product's URL to one of its categories, deciding at 404 time and storing
 * nothing (PLAN-I §6.8, option B).
 *
 * The matcher asks it in the not-found stage once the not-found-only rules have missed, so the
 * storefront and the GraphQL `route` query answer a disabled product's URL the same way.
 *
 * Which URLs (C1, "own URL only"): a product's own rewrite is always found. A category-path URL is
 * found only where the store keeps category-path rewrites (`catalog/seo/generate_category_product_rewrites`);
 * with core's default, core resolves it only for products in the category index, which a disabled
 * product is not in, so it stays a plain 404 (a not-found-only rule can still cover it). Magento
 * 2.4.7 is the exception: its URL generation for All Store Views ignores that setting, so products
 * saved there have stored category-path rewrites, and those URLs are found too.
 *
 * Nothing is counted: no rule answers, so there is no hit to record. When the automatic status code
 * is 410 the answer is "410 Gone" with no location, and with an invalid configured code the
 * feature does nothing (the plain 404 stays).
 */
class ProductRedirect
{
    /**
     * @param Config $config
     * @param UrlFinderInterface $urlFinder Core's lookup, the same one the storefront router uses
     * @param ProductResource $productResource For the raw status read
     * @param CategoryChooser $categoryChooser
     * @param Fallback $fallback
     */
    public function __construct(
        private readonly Config $config,
        private readonly UrlFinderInterface $urlFinder,
        private readonly ProductResource $productResource,
        private readonly CategoryChooser $categoryChooser,
        private readonly Fallback $fallback
    ) {
    }

    /**
     * The redirect for a disabled product's URL in the store view, or null.
     *
     * The switch is read first, so a store view that hasn't turned the feature on costs no query.
     * Then one rewrite lookup; only a product's own, non-redirecting rewrite counts (a 301 history
     * row is Magento's to follow). The product's status is read raw, at the store view (website
     * scope falls back to the default value), because a loaded product would hide a disabled one.
     * Null means "not mine": the request keeps its plain 404.
     *
     * @param string $path The request path, decoded, without leading or trailing slashes
     * @param int $storeId
     * @return MatchResultInterface|null
     */
    public function resolve(string $path, int $storeId): ?MatchResultInterface
    {
        if (!$this->config->isDisabledProductRedirectEnabled($storeId)) {
            return null;
        }
        $rewrite = $this->urlFinder->findOneByData([
            UrlRewrite::REQUEST_PATH => $path,
            UrlRewrite::STORE_ID     => $storeId,
        ]);
        if ($rewrite === null
            || $rewrite->getEntityType() !== 'product'
            || (int) $rewrite->getRedirectType() !== 0
        ) {
            return null;
        }
        $productId = (int) $rewrite->getEntityId();
        $status    = $this->productResource->getAttributeRawValue($productId, 'status', $storeId);
        // No value (false) reads as 0, which is not "disabled", like any other status.
        if ((int) $status !== Status::STATUS_DISABLED) {
            return null;
        }

        $statusCode = $this->config->getAutomaticRedirectType($storeId);
        if ($statusCode === null) {
            // The configured type is not a status code (Config has reported it): ignore the feature.
            return null;
        }
        if ($statusCode === MatchResult::GONE) {
            // "410 Gone" for every automatic answer: no category is looked up, Fallback answers gone.
            return $this->fallback->answer($storeId, null, $statusCode);
        }
        $ownId  = $rewrite->getMetadata()['category_id'] ?? null;
        $choice = $this->categoryChooser->choose($productId, $storeId, $ownId === null ? null : (int) $ownId);
        if ($choice === null) {
            return $this->fallback->answer($storeId, null, $statusCode);
        }

        return new MatchResult(
            null,
            RedirectMatcherInterface::STAGE_NOT_FOUND,
            $statusCode,
            $choice['request_path'],
            true
        );
    }
}

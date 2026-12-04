<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\TestUrl;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Explain;

/**
 * Asks "what would the storefront do with this URL?" and says it in words.
 *
 * The one entry point of Test a URL and `redirect:test`: it checks the input, asks Explain (which
 * is the matcher's own decision, and counts no hits) and has Narrator word the answer.
 *
 * @phpstan-import-type Report from Narrator
 */
class Inspector
{
    /**
     * @param Explain $explain
     * @param Narrator $narrator
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Explain $explain,
        private readonly Narrator $narrator,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Explain how a URL is answered in a store view.
     *
     * @param string $url A full URL, or a path relative to the store view's base URL
     * @param int $storeId A store view ID; the admin pseudo store view (0) is not one
     * @throws LocalizedException The URL is empty, or the store view does not exist
     * @return mixed[]
     * @phpstan-return Report
     */
    public function inspect(string $url, int $storeId): array
    {
        $url = trim($url);
        if ($url === '') {
            throw new LocalizedException(__('Enter the address or path to test.'));
        }
        if ($storeId < 1) {
            throw new LocalizedException(__('Choose a store.'));
        }

        try {
            $store = $this->storeManager->getStore($storeId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('The chosen store does not exist.'));
        }

        return $this->narrator->narrate($this->explain->explain($url, (int) $store->getId()), $store->getName());
    }
}

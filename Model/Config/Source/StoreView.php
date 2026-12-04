<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Every store view as one flat option, "Website › Store › Store View", for Test a URL's select.
 *
 * The admin pseudo store view (ID 0) is not offered: a URL is tested as a shopper in a real store
 * view would meet it. The form and grid use core's store options (which add "All Store Views")
 * instead, since a rule can apply to all store views and a test cannot.
 */
class StoreView implements OptionSourceInterface
{
    /**
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Options in the order the store manager lists the store views.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach ($this->storeManager->getStores() as $store) {
            $label = \sprintf(
                '%s › %s › %s',
                $this->storeManager->getWebsite($store->getWebsiteId())->getName(),
                $this->storeManager->getGroup((string) $store->getStoreGroupId())->getName(),
                $store->getName()
            );
            $options[] = ['value' => (int) $store->getId(), 'label' => $label];
        }

        return $options;
    }
}

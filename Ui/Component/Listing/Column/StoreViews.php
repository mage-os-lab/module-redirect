<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * The grid's store view column: "All Store Views", or the names of the store views a rule covers.
 *
 * Core's store column is not used: it prints website names unescaped as HTML, and shows nothing for
 * a rule that covers only store view 0. This one yields plain text, which the grid prints with a
 * text binding. The column is named `store_id` so its select filter (core's store options) filters
 * on the store views a rule applies to; the row's list is read from `store_ids`.
 */
class StoreViews extends Column
{
    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param StoreManagerInterface $storeManager
     * @param mixed[] $components
     * @param mixed[] $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly StoreManagerInterface $storeManager,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * Give each row the text for its cell.
     *
     * @param mixed[] $dataSource
     * @return mixed[]
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $stores = $this->storeManager->getStores(true);
        $name   = (string) $this->getData('name');
        foreach ($dataSource['data']['items'] as &$item) {
            $labels = [];
            foreach ((array) ($item[RedirectInterface::STORE_IDS] ?? []) as $storeId) {
                $labels[] = (int) $storeId === 0
                    ? (string) __('All Store Views')
                    // A store view deleted since (the link goes with it) cannot be named; its ID is
                    // the honest label.
                    : (isset($stores[(int) $storeId]) ? $stores[(int) $storeId]->getName() : '#' . (int) $storeId);
            }
            $item[$name] = implode(', ', $labels);
        }

        return $dataSource;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

/**
 * CMS pages by ID, for the form's "CMS page" target.
 *
 * A rule stores the page's ID, not its identifier, so the rule survives the page being renamed.
 * (Core's Cms\Model\Config\Source\Page offers identifiers as values, which is why it is not used.)
 * Whether the page is active in a store view is decided when the rule fires, as for every entity
 * target, so inactive pages are listed too.
 *
 * Only the three columns the option needs are read: a page's content can be large, and the select
 * lists every page of the shop.
 */
class CmsPage implements OptionSourceInterface
{
    /**
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * One option per page, by title: "Title (identifier)".
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToSelect(['page_id', 'title', 'identifier']);
        $collection->setOrder('title', 'ASC');

        $options = [];
        foreach ($collection->getItems() as $page) {
            $options[] = [
                'value' => (int) $page->getId(),
                'label' => \sprintf('%s (%s)', (string) $page->getTitle(), (string) $page->getIdentifier()),
            ];
        }

        return $options;
    }
}

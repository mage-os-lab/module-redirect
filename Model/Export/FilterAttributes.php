<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Export;

use Magento\Eav\Model\Entity\AttributeFactory;
use Magento\Framework\Data\Collection;
use Magento\Framework\Data\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Import\Columns;

/**
 * The filters core's export form (System > Export) offers for Redirect Rules.
 *
 * Core builds that form from a collection of EAV attributes, one per filterable field; a rule isn't
 * an EAV entity, so the attributes here are in-memory stand-ins, as Inventory's stock source export
 * does it. The form picks each field's control from its backend type: text → contains, a fixed set of
 * options → drop-down, date → from/to, whole number → from/to.
 *
 * `hits` is a filter only (it isn't a column), so that the rules nobody reaches can be exported.
 * `category_targets` is not a filter at all: it narrows nothing, and only chooses how a category
 * target is written (a name path, the default, or an ID). It sits on the form because that is where
 * core lets an export take a choice.
 */
class FilterAttributes
{
    public const HITS = 'hits';

    public const CATEGORY_TARGETS = 'category_targets';

    public const CATEGORY_AS_PATH = 'path';

    public const CATEGORY_AS_ID = 'id';

    /**
     * @param CollectionFactory $collectionFactory
     * @param AttributeFactory $attributeFactory
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly AttributeFactory $attributeFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * The filter fields, as an attribute collection the export form can render.
     *
     * @return Collection
     */
    public function get(): Collection
    {
        $collection = $this->collectionFactory->create();

        $yesNo = ['1' => (string) __('Yes'), '0' => (string) __('No')];
        $this->add($collection, Columns::REQUEST_PATH, __('Request Path (contains)'), 'varchar');
        $this->add(
            $collection,
            Columns::REDIRECT_TYPE,
            __('Redirect Type'),
            'int',
            array_combine(
                array_map('strval', RedirectInterface::REDIRECT_TYPES),
                array_map('strval', RedirectInterface::REDIRECT_TYPES)
            )
        );
        $this->add($collection, Columns::STORE_VIEW_CODE, __('Store'), 'int', $this->storeViews());
        $this->add($collection, Columns::NOT_FOUND_ONLY, __('Only When Not Found'), 'int', $yesNo);
        $this->add($collection, Columns::IS_ACTIVE, __('Active'), 'int', $yesNo);
        $this->add($collection, Columns::EXPIRES_AT, __('Expires'), 'datetime');
        $this->add($collection, Columns::SOURCE, __('Source'), 'varchar', [
            RedirectInterface::SOURCE_MANUAL => (string) __('Manual'),
            RedirectInterface::SOURCE_AUTO   => (string) __('Automatic'),
        ]);
        $this->add($collection, self::HITS, __('Hits'), 'int');
        $this->add($collection, self::CATEGORY_TARGETS, __('Category targets as'), 'varchar', [
            self::CATEGORY_AS_PATH => (string) __('Name path'),
            self::CATEGORY_AS_ID   => (string) __('ID'),
        ]);

        return $collection;
    }

    /**
     * Add one filter field.
     *
     * @param Collection $collection
     * @param string $code
     * @param \Magento\Framework\Phrase|string $label
     * @param string $backendType
     * @param string[]|null $options Value => label, for a drop-down
     * @return void
     */
    private function add(
        Collection $collection,
        string $code,
        \Magento\Framework\Phrase|string $label,
        string $backendType,
        ?array $options = null
    ): void {
        $attribute = $this->attributeFactory->create();
        $attribute->setId($code);
        $attribute->setAttributeCode($code);
        $attribute->setDefaultFrontendLabel((string) $label);
        $attribute->setBackendType($backendType);
        if ($options !== null) {
            $attribute->setFilterOptions($options);
        }
        $collection->addItem($attribute);
    }

    /**
     * The store view filter's options: store view ID => label, all store views first.
     *
     * @return string[]
     */
    private function storeViews(): array
    {
        $options = ['0' => (string) __('All Store Views')];
        foreach ($this->storeManager->getStores() as $store) {
            $options[(string) $store->getId()] = $store->getName() . ' (' . $store->getCode() . ')';
        }

        return $options;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * What a rule points at: a URL or path, or a product, category or CMS page resolved per store view
 * when the rule fires. URL first, the column's default.
 */
class TargetType implements OptionSourceInterface
{
    /**
     * One option per RedirectInterface::TARGET_TYPE_* constant.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => RedirectInterface::TARGET_TYPE_URL, 'label' => (string) __('URL or path')],
            ['value' => RedirectInterface::TARGET_TYPE_PRODUCT, 'label' => (string) __('Product')],
            ['value' => RedirectInterface::TARGET_TYPE_CATEGORY, 'label' => (string) __('Category')],
            ['value' => RedirectInterface::TARGET_TYPE_CMS_PAGE, 'label' => (string) __('CMS page')],
        ];
    }
}

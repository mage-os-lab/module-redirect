<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * When a rule applies, as the grid's "Stage" column and filter read the `not_found_only` flag:
 * always (before Magento looks for a page), or only when Magento would answer 404.
 */
class Stage implements OptionSourceInterface
{
    /**
     * The flag's two values, 0 (always) first.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 0, 'label' => (string) __('Always')],
            ['value' => 1, 'label' => (string) __('Only when not found')],
        ];
    }
}

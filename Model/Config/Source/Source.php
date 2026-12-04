<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Where a rule came from, for the grid's "Source" column and filter: added by hand (admin, REST,
 * import), or created by the module for a product whose URLs were removed.
 */
class Source implements OptionSourceInterface
{
    /**
     * One option per RedirectInterface::SOURCE_* constant.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => RedirectInterface::SOURCE_MANUAL, 'label' => (string) __('Manual')],
            ['value' => RedirectInterface::SOURCE_AUTO, 'label' => (string) __('Automatic')],
        ];
    }
}

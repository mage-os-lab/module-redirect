<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Another source's options, behind an empty first option, for the settings page's selects.
 *
 * A select shows a stored value it has no option for as its first option, and a save then writes that
 * option: an invalid stored value would look valid and be replaced without anyone choosing. With an
 * empty option first, such a value shows as empty, the field is required, and the setting's backend
 * model refuses an empty save. The inner source stays the list of what is valid: the backend models
 * and the code read that one, never this.
 *
 * Declared as virtual types over the real sources in etc/di.xml, so each select names one in system.xml.
 */
class WithEmptyOption implements OptionSourceInterface
{
    /**
     * @param OptionSourceInterface $source The valid options
     */
    public function __construct(
        private readonly OptionSourceInterface $source
    ) {
    }

    /**
     * The empty option, then the source's own.
     *
     * @return array<int, array{value: int|string, label: string}>
     */
    public function toOptionArray(): array
    {
        return array_merge(
            [['value' => '', 'label' => (string) __('-- Please Select --')]],
            array_values($this->source->toOptionArray())
        );
    }
}

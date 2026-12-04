<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Model\Config;

/**
 * Where an automatic redirect goes when its category is gone or inactive
 * (Redirects › Automatic Redirects › If the Category Is Not Available).
 *
 * The home page comes first: Config::getFallback() reads an unknown stored value as the home page
 * (D3), and a select shows an unknown stored value as its first option, so saving the form never
 * changes what the code was already doing.
 */
class Fallback implements OptionSourceInterface
{
    /**
     * One option per Config::FALLBACK_* constant.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => Config::FALLBACK_HOME, 'label' => (string) __('Home page')],
            ['value' => Config::FALLBACK_GONE, 'label' => (string) __('"410 Gone" page')],
            ['value' => Config::FALLBACK_NOT_FOUND, 'label' => (string) __('Standard "404 Not Found" page')],
            ['value' => Config::FALLBACK_URL, 'label' => (string) __('Custom URL')],
        ];
    }
}

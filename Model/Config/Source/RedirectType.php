<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * The status codes a rule may answer with, for the form's select and the grid's column and filter.
 *
 * Built from RedirectInterface::REDIRECT_TYPES, so a status code the interface adds shows up here
 * without a second list to keep; a code with no label of its own is listed by its number.
 */
class RedirectType implements OptionSourceInterface
{
    /**
     * Options in the order of REDIRECT_TYPES, 301 first: the form's default.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach (RedirectInterface::REDIRECT_TYPES as $code) {
            $options[] = ['value' => $code, 'label' => $this->label($code)];
        }

        return $options;
    }

    /**
     * What a merchant reads for a status code.
     *
     * @param int $code
     * @return string
     */
    private function label(int $code): string
    {
        return match ($code) {
            301 => (string) __('301 Moved Permanently'),
            302 => (string) __('302 Found (temporary)'),
            307 => (string) __('307 Temporary Redirect'),
            308 => (string) __('308 Permanent Redirect'),
            410 => (string) __('410 Gone (show the not-found page)'),
            default => (string) $code,
        };
    }
}

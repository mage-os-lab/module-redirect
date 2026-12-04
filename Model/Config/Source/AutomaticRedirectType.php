<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Redirect\Model\Config;

/**
 * The status codes an automatic redirect may use (Redirects › Automatic Redirects › Redirect Type).
 *
 * 301 comes first: Config::getAutomaticRedirectType() reads an unset value as 301, and a select shows
 * an unset or unknown stored value as its first option. 410 is not offered: it is a fallback, not a
 * redirect (a hand-written 410 is still honored on reading).
 */
class AutomaticRedirectType implements OptionSourceInterface
{
    /**
     * Options for Config::AUTOMATIC_REDIRECT_TYPES, in that order.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Config::AUTOMATIC_REDIRECT_TYPES as $code) {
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
            default => (string) $code,
        };
    }
}

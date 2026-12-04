<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Validates a Yes/No setting when the configuration is saved: exactly `0` or `1`.
 *
 * The select shows an empty option first, so a stored value that is neither shows as empty rather than
 * as Yes or No. Saving that empty choice is refused here, as is `config:set` with anything else, so no
 * setting is ever written that the admin could not have chosen. A store view or website that uses the
 * default (Use Default) saves no value at all, so this isn't asked.
 */
class YesNoSwitch extends Value
{
    /**
     * Refuse anything but 0 or 1 before it is saved; store it trimmed.
     *
     * @throws LocalizedException
     * @return $this
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '0' && $value !== '1') {
            throw new LocalizedException(__('%1: choose Yes or No.', $this->label()));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * The setting's label as the admin reads it, falling back to its path.
     *
     * @return string
     */
    private function label(): string
    {
        $field = (string) $this->getData('field_config/label');

        return $field !== '' ? (string) __($field) : (string) $this->getPath();
    }
}

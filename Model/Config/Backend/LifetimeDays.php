<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Validates `automatic/lifetime_days` when the configuration is saved.
 *
 * Only the browser checked it, and a huge value overflows to a float: the expiry date calculation
 * then throws under strict types and every automatic rule fails to save. Empty or 0 means the rules
 * never expire; otherwise a whole number of days from 1 to 36500 (about a hundred years).
 */
class LifetimeDays extends Value
{
    public const MAX_DAYS = 36500;

    /**
     * Refuse an unusable value before it is saved; store it trimmed.
     *
     * @throws LocalizedException
     * @return $this
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if (!$this->isAcceptable($value)) {
            throw new LocalizedException(__(
                'Keep Automatic Redirects For (Days): enter a whole number from 1 to %1, or leave it empty or 0'
                . ' to keep them forever.',
                self::MAX_DAYS
            ));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * Whether a value is empty, 0, or a whole number of days from 1 to MAX_DAYS.
     *
     * Checked as a digit string before any number conversion, so an overflowing value is refused
     * rather than turned into a float.
     *
     * @param string $value
     * @return bool
     */
    public function isAcceptable(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        if (preg_match('/^[0-9]{1,6}$/', $value) !== 1) {
            return false;
        }

        return (int) $value <= self::MAX_DAYS;
    }
}

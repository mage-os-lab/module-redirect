<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Redirect;

use Magento\Framework\Phrase;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Finds a stored on/off flag that holds neither 0 nor 1, for the rule form.
 *
 * "Active" and "Only When Not Found" are toggles, and a toggle can only show on or off. A row edited
 * by hand to hold 2, say, would be shown as one of the two, and saving the form would write it
 * without anyone having decided. The form therefore says so and asks for a confirmation, and Save
 * refuses until it is given. The check reads the raw stored value, never the model's boolean cast,
 * which turns 2 into true and hides the problem.
 */
class StoredFlags
{
    /**
     * The flags the form shows as toggles.
     */
    private const FIELDS = [RedirectInterface::IS_ACTIVE, RedirectInterface::NOT_FOUND_ONLY];

    /**
     * The flags of a stored row that are not exactly 0 or 1.
     *
     * A flag that isn't in the row, or is null, is not reported: the column is not nullable, so that is a
     * rule that was never stored, and the model reads it as the column's default.
     *
     * @param mixed[] $row The rule's raw stored fields
     * @return array<string, string> Field code => the stored value as text
     */
    public function invalid(array $row): array
    {
        $invalid = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            if ($value === null || $value === 0 || $value === 1 || $value === '0' || $value === '1') {
                continue;
            }
            $invalid[$field] = \is_scalar($value) ? (string) $value : '(not a number)';
        }

        return $invalid;
    }

    /**
     * The flag's name as the form labels it.
     *
     * @param string $field
     * @return string
     */
    public function label(string $field): string
    {
        return match ($field) {
            RedirectInterface::IS_ACTIVE      => (string) __('Active'),
            RedirectInterface::NOT_FOUND_ONLY => (string) __('Only When Not Found'),
            default                           => $field,
        };
    }

    /**
     * What the form says about the flags found by invalid().
     *
     * @param string[] $invalid Field code => stored value
     * @phpstan-param array<string, string> $invalid
     * @return string
     */
    public function notice(array $invalid): string
    {
        $parts = [];
        foreach ($invalid as $field => $value) {
            $parts[] = (string) __('"%1" holds %2, which isn\'t on or off.', $this->label($field), $value);
        }
        $parts[] = \count($invalid) > 1
            ? (string) __('Set them as intended and confirm below.')
            : (string) __('Set it as intended and confirm below.');

        return implode(' ', $parts);
    }

    /**
     * What Save says when a rule holding such a flag is saved without the confirmation.
     *
     * @param string[] $invalid Field code => stored value
     * @phpstan-param array<string, string> $invalid
     * @return Phrase
     */
    public function refusal(array $invalid): Phrase
    {
        $held = [];
        foreach ($invalid as $field => $value) {
            $held[] = \sprintf('"%s" (%s)', $this->label($field), $value);
        }

        return __(
            'This rule holds a stored value that isn\'t on or off: %1. Set the toggles as intended, tick the'
            . ' confirmation box, and save again.',
            implode(', ', $held)
        );
    }
}

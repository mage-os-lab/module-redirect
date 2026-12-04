<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\Message;

use Magento\Framework\Exception\AbstractAggregateException;
use Magento\Framework\Exception\LocalizedException;

/**
 * The messages an admin should read for a failed save, one per problem.
 *
 * The Validator reports every problem at once, but with more than one Magento's InputException
 * keeps only a generic "One or more input exceptions have occurred." as its message; the problems
 * themselves are in getErrors(). Showing the generic text would tell the merchant nothing, so the
 * save and the mass actions ask here.
 *
 * The Validator names a field by its code (`"request_path"`), which is right for REST, where the code
 * is the field's name, and wrong in the admin, where the field has a label. The admin's messages are
 * therefore rewritten here, not in the Validator, which REST shares: each quoted field code becomes
 * the label the form and grid show.
 */
class ErrorList
{
    /**
     * Every problem the exception carries, with field codes replaced by their labels.
     *
     * An exception that carries none gives its own message.
     *
     * @param LocalizedException $exception
     * @return string[]
     */
    public function of(LocalizedException $exception): array
    {
        if ($exception instanceof AbstractAggregateException) {
            $messages = [];
            foreach ($exception->getErrors() as $error) {
                $messages[] = $this->withLabels($error->getMessage());
            }
            if ($messages !== []) {
                return $messages;
            }
        }

        return [$this->withLabels($exception->getMessage())];
    }

    /**
     * The message with each quoted field code swapped for its label.
     *
     * Only a code in double quotes is touched, so a path or a target that happens to contain one of
     * the words is left alone.
     *
     * @param string $message
     * @return string
     */
    private function withLabels(string $message): string
    {
        $labels = [
            '"request_path"'   => '"' . __('Request Path') . '"',
            '"target_path"'    => '"' . __('Target URL or Path') . '"',
            '"target_type"'    => '"' . __('Redirect To') . '"',
            '"redirect_type"'  => '"' . __('Redirect Type') . '"',
            '"not_found_only"' => '"' . __('Only When Not Found') . '"',
            '"is_active"'      => '"' . __('Active') . '"',
            '"store_ids"'      => '"' . __('Store') . '"',
            '"expires_at"'     => '"' . __('Expires') . '"',
            '"comment"'        => '"' . __('Comment') . '"',
            '"source"'         => '"' . __('Source') . '"',
            '"sort_order"'     => '"' . __('Priority') . '"',
            '"target_entity_id"' => '"' . $this->entityLabel($message) . '"',
        ];

        return strtr($message, $labels);
    }

    /**
     * The label of the entity ID field the message is about: the form has one per target type.
     *
     * The Validator names the type in the same message ("when "target_type" is product"); without
     * one, the generic "Redirect To" is the honest label. The message about the installation root
     * category (ID 0) is about the category field and says so by name.
     *
     * @param string $message
     * @return string
     */
    private function entityLabel(string $message): string
    {
        if (str_contains($message, 'the installation root category')) {
            return (string) __('Category');
        }
        if (preg_match('/\bis (product|category|cms_page)\b/', $message, $found) === 1) {
            return match ($found[1]) {
                'product'  => (string) __('Product ID'),
                'category' => (string) __('Category'),
                default    => (string) __('CMS Page'),
            };
        }

        return (string) __('Redirect To');
    }
}

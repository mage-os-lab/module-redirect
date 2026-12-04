<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect\Edit;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

/**
 * Delete the rule being edited; not shown for a new rule or without the delete grant.
 */
class DeleteButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * @inheritdoc
     *
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        if ($this->getRedirectId() === null || !$this->isAllowed('MageOS_Redirect::redirect_delete')) {
            return [];
        }

        return [
            'label'      => (string) __('Delete'),
            'class'      => 'delete',
            // The third deleteConfirm() argument makes the confirmation a POST with the form key,
            // not a plain GET redirect, which Delete refuses.
            'on_click'   => \sprintf(
                'deleteConfirm(%s, %s, {data: {}})',
                $this->jsString((string) __('Are you sure you want to delete this redirect?')),
                $this->jsString($this->getUrl('*/*/delete', ['redirect_id' => $this->getRedirectId()]))
            ),
            'sort_order' => 20,
        ];
    }

    /**
     * A JavaScript string literal for the button's inline handler.
     *
     * The text is a translation, which may hold an apostrophe or a quote, and the handler sits inside
     * an HTML attribute. JSON_HEX_* writes the characters that would end the literal or the attribute
     * (' " < > &) as \u escapes, so the literal is safe in both.
     *
     * @param string $text
     * @return string
     */
    private function jsString(string $text): string
    {
        return (string) json_encode(
            $text,
            JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }
}

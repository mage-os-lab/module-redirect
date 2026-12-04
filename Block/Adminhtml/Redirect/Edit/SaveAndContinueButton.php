<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect\Edit;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

/**
 * Save and stay on the form (the `back` parameter makes Save return here); not shown without the
 * save grant.
 */
class SaveAndContinueButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * @inheritdoc
     *
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        if (!$this->isAllowed('MageOS_Redirect::redirect_save')) {
            return [];
        }

        return [
            'label'          => (string) __('Save & Continue Edit'),
            'class'          => 'save',
            'data_attribute' => [
                'mage-init' => [
                    'buttonAdapter' => [
                        'actions' => [
                            [
                                'targetName' => 'mageos_redirect_form.mageos_redirect_form',
                                'actionName' => 'save',
                                'params'     => [true, ['back' => 'edit']],
                            ],
                        ],
                    ],
                ],
            ],
            'sort_order'     => 80,
        ];
    }
}

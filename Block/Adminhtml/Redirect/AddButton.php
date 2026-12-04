<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use MageOS\Redirect\Block\Adminhtml\Redirect\Edit\GenericButton;

/**
 * The grid's "Add Redirect" button; not shown without the save grant.
 */
class AddButton extends GenericButton implements ButtonProviderInterface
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
            'label'      => (string) __('Add Redirect'),
            'on_click'   => \sprintf("location.href = '%s';", $this->getUrl('*/*/new')),
            'class'      => 'primary',
            'sort_order' => 30,
        ];
    }
}

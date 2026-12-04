<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect;

use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;
use MageOS\Redirect\Block\Adminhtml\Redirect\Edit\GenericButton;

/**
 * The grid's "Test a URL" button, which opens the page that says what the storefront would do with
 * an address.
 */
class TestUrlButton extends GenericButton implements ButtonProviderInterface
{
    /**
     * @inheritdoc
     *
     * @return array<string, mixed>
     */
    public function getButtonData(): array
    {
        return [
            'label'      => (string) __('Test a URL'),
            'on_click'   => \sprintf("location.href = '%s';", $this->getUrl('*/*/testUrl')),
            'class'      => 'secondary',
            'sort_order' => 20,
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\View\Result\PageFactory;

/**
 * Test a URL: the page that says what the storefront would do with an address.
 *
 * It shows the form (GET), and the explanation too when `url` and `store_id` arrive (the form posts
 * them). The block asks the matcher through Ui\TestUrl\Inspector; this action only renders. Asking
 * writes nothing and counts no hits, so it needs the view grant only, and both methods are allowed.
 */
class TestUrl extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect';

    /**
     * @param Context $context
     * @param PageFactory $resultPageFactory
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $resultPageFactory
    ) {
        parent::__construct($context);
    }

    /**
     * Render the page.
     *
     * @return Page
     */
    public function execute(): Page
    {
        /** @var Page $resultPage */
        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu(self::ADMIN_RESOURCE);
        $resultPage->getConfig()->getTitle()->prepend((string) __('Test a URL'));

        return $resultPage;
    }
}

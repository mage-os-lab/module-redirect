<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Result\PageFactory;
use MageOS\Redirect\Api\RedirectRepositoryInterface;

/**
 * The form for a rule, or an empty one for a new rule.
 *
 * Viewing needs only the view grant; the form hides its Save button without the save grant, and
 * Save enforces it.
 */
class Edit extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect';

    /**
     * @param Context $context
     * @param PageFactory $resultPageFactory
     * @param RedirectRepositoryInterface $redirectRepository
     */
    public function __construct(
        Context $context,
        private readonly PageFactory $resultPageFactory,
        private readonly RedirectRepositoryInterface $redirectRepository
    ) {
        parent::__construct($context);
    }

    /**
     * Render the form; a rule that no longer exists goes back to the grid with an error.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $redirectId = (int) $this->getRequest()->getParam('redirect_id');
        if ($redirectId !== 0) {
            try {
                $this->redirectRepository->getById($redirectId);
            } catch (NoSuchEntityException) {
                $this->messageManager->addErrorMessage((string) __('This redirect no longer exists.'));

                return $this->resultRedirectFactory->create()->setPath('*/*/');
            }
        }

        /** @var Page $resultPage */
        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu(self::ADMIN_RESOURCE);
        $resultPage->getConfig()->getTitle()->prepend(
            $redirectId !== 0 ? (string) __('Edit Redirect') : (string) __('New Redirect')
        );

        return $resultPage;
    }
}

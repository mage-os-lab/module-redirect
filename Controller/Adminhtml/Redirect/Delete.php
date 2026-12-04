<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Redirect\Api\RedirectRepositoryInterface;

/**
 * Delete one rule. POST only, so a link, a prefetch or an image tag can't delete.
 */
class Delete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect_delete';

    /**
     * @param Context $context
     * @param RedirectRepositoryInterface $redirectRepository
     */
    public function __construct(
        Context $context,
        private readonly RedirectRepositoryInterface $redirectRepository
    ) {
        parent::__construct($context);
    }

    /**
     * Delete the rule named by the `redirect_id` parameter and go back to the grid.
     *
     * The change event (rule cache, page purge, sitemap rebuild) comes from the model's delete
     * events, not from here.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create()->setPath('*/*/');
        $redirectId     = (int) $this->getRequest()->getParam('redirect_id');
        if ($redirectId === 0) {
            $this->messageManager->addErrorMessage((string) __('No redirect was chosen to delete.'));

            return $resultRedirect;
        }

        try {
            $this->redirectRepository->deleteById($redirectId);
            $this->messageManager->addSuccessMessage((string) __('The redirect has been deleted.'));
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage((string) __('This redirect no longer exists.'));
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage(
                $exception,
                (string) __('Something went wrong while deleting the redirect.')
            );
        }

        return $resultRedirect;
    }
}

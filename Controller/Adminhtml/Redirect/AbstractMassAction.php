<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\ChangeBuffer;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use MageOS\Redirect\Ui\Message\ErrorList;

/**
 * A grid mass action: the rules selected in the grid, one at a time through the repository.
 *
 * Core's mass-action filter turns the grid's selection, "select all" under the grid's filters
 * included, into rule IDs. Each rule is then loaded and saved or deleted through the repository, as
 * the form's are, so the Validator runs on every save and the rule's change events fire. The rules
 * are not saved from the filter's collection: a model loaded by a collection holds no stored data,
 * so its save would write back every column.
 *
 * The whole run is inside ChangeBuffer::collect(), so a mass action of any size is one change event:
 * one rule-cache clean, one page purge, one sitemap rebuild request. It is not wrapped in a
 * transaction of its own: the buffer relies on each save's commit callbacks running at its own
 * commit. A rule that fails is reported by ID and the rest still run.
 */
abstract class AbstractMassAction extends Action implements HttpPostActionInterface
{
    /**
     * @param Context $context
     * @param Filter $filter
     * @param CollectionFactory $collectionFactory
     * @param RedirectRepositoryInterface $redirectRepository
     * @param ChangeBuffer $changeBuffer
     * @param ErrorList $errorList
     */
    public function __construct(
        Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        protected readonly RedirectRepositoryInterface $redirectRepository,
        private readonly ChangeBuffer $changeBuffer,
        private readonly ErrorList $errorList
    ) {
        parent::__construct($context);
    }

    /**
     * Apply the action to each selected rule, and say how many it applied to and which failed.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create()->setPath('*/*/');
        try {
            $redirectIds = $this->filter->getCollection($this->collectionFactory->create())->getAllIds();
        } catch (LocalizedException $exception) {
            // Nothing selected, or a selection the grid could not resolve.
            $this->messageManager->addErrorMessage($exception->getMessage());

            return $resultRedirect;
        }

        $applied = $this->changeBuffer->collect(function () use ($redirectIds): int {
            $applied = 0;
            foreach ($redirectIds as $redirectId) {
                try {
                    $this->apply((int) $redirectId);
                    $applied++;
                } catch (LocalizedException $exception) {
                    foreach ($this->errorList->of($exception) as $message) {
                        $this->messageManager->addErrorMessage(
                            (string) __('Redirect %1 was not changed: %2', $redirectId, $message)
                        );
                    }
                } catch (\Exception $exception) {
                    $this->messageManager->addExceptionMessage(
                        $exception,
                        (string) __('Redirect %1 was not changed: something went wrong.', $redirectId)
                    );
                }
            }

            return $applied;
        });

        if ($applied > 0) {
            $this->messageManager->addSuccessMessage((string) $this->appliedMessage($applied));
        }

        return $resultRedirect;
    }

    /**
     * Apply the action to one rule.
     *
     * @param int $redirectId
     * @throws \Exception The rule is gone, or the repository refused or could not save or delete it
     * @return void
     */
    abstract protected function apply(int $redirectId): void;

    /**
     * The message for the rules the action applied to.
     *
     * @param int $count
     * @return Phrase
     */
    abstract protected function appliedMessage(int $count): Phrase;
}

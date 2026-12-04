<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Phrase;

/**
 * Enable or disable the rules selected in the grid: `status` = 1 enables, 0 disables.
 *
 * Any other value is refused rather than read as one of the two, since reading a missing or mangled
 * parameter as "disable" would switch off redirects nobody chose to switch off.
 */
class MassStatus extends AbstractMassAction
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect_save';

    /**
     * The status asked for; null until execute() has read and accepted the parameter.
     *
     * @var bool|null
     */
    private ?bool $enable = null;

    /**
     * Refuse an unknown status before anything is selected or changed.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $status = $this->getRequest()->getParam('status');
        if ($status !== '1' && $status !== '0' && $status !== 1 && $status !== 0) {
            $this->messageManager->addErrorMessage((string) __('Choose Enable or Disable.'));

            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }
        $this->enable = (bool) (int) $status;

        return parent::execute();
    }

    /**
     * Save the rule with its new status.
     *
     * It goes through the repository, so the Validator runs: enabling a rule whose expiry has passed
     * is refused, with the message that says to set a new date. Disabling such a rule is allowed:
     * the repository passes the stored rule to the Validator, which skips the past-date check when
     * the only change is switching the rule off.
     *
     * @inheritdoc
     */
    protected function apply(int $redirectId): void
    {
        $redirect = $this->redirectRepository->getById($redirectId);
        $redirect->setIsActive((bool) $this->enable);
        $this->redirectRepository->save($redirect);
    }

    /**
     * @inheritdoc
     */
    protected function appliedMessage(int $count): Phrase
    {
        return $this->enable ? __('Redirects enabled: %1.', $count) : __('Redirects disabled: %1.', $count);
    }
}

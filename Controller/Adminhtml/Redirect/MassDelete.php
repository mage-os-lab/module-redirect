<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Framework\Phrase;

/**
 * Delete the rules selected in the grid.
 */
class MassDelete extends AbstractMassAction
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect_delete';

    /**
     * @inheritdoc
     */
    protected function apply(int $redirectId): void
    {
        $this->redirectRepository->deleteById($redirectId);
    }

    /**
     * @inheritdoc
     */
    protected function appliedMessage(int $count): Phrase
    {
        return __('Redirects deleted: %1.', $count);
    }
}

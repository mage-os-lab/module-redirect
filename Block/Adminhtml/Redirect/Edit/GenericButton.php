<?php

declare(strict_types=1);

namespace MageOS\Redirect\Block\Adminhtml\Redirect\Edit;

use Magento\Backend\Block\Widget\Context;

/**
 * What the form's buttons share: the rule being edited, URLs, and the admin's grants.
 */
class GenericButton
{
    /**
     * @param Context $context
     */
    public function __construct(
        protected readonly Context $context
    ) {
    }

    /**
     * The ID of the rule being edited; null for a new rule.
     *
     * @return int|null
     */
    public function getRedirectId(): ?int
    {
        $redirectId = (int) $this->context->getRequest()->getParam('redirect_id');

        return $redirectId !== 0 ? $redirectId : null;
    }

    /**
     * Build an admin URL.
     *
     * @param string $route
     * @param mixed[] $params
     * @return string
     */
    public function getUrl(string $route = '', array $params = []): string
    {
        return $this->context->getUrlBuilder()->getUrl($route, $params);
    }

    /**
     * Whether the admin has a grant. A button the admin could press only to be refused is not shown.
     *
     * @param string $resource
     * @return bool
     */
    protected function isAllowed(string $resource): bool
    {
        return $this->context->getAuthorization()->isAllowed($resource);
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\Component\Listing\MassAction;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Ui\Component\Action;

/**
 * A grid mass action that is left out for an admin who may not run it.
 *
 * Core's mass actions have no ACL setting of their own: the controller refuses the request, but the
 * grid still offers the action. Core does let a mass action be switched off through its
 * `actionDisable` setting ("Disable and remove this action", which `MassAction::prepare()` honours),
 * so this class sets that when the admin lacks the resource named in the action's `aclResource`
 * data item. The controllers keep their own ADMIN_RESOURCE: this only stops the grid offering what
 * would be refused.
 */
class GatedAction extends Action
{
    /**
     * @param ContextInterface $context
     * @param AuthorizationInterface $authorization
     * @param mixed[] $components
     * @param mixed[] $data
     * @param array|\JsonSerializable|null $actions Led by core's own type: setup:di:compile reads only
     *                                              the first type of this tag and rejects anything but `array`
     * @phpstan-param array<mixed>|\JsonSerializable|null $actions
     */
    public function __construct(
        ContextInterface $context,
        private readonly AuthorizationInterface $authorization,
        array $components = [],
        array $data = [],
        $actions = null
    ) {
        parent::__construct($context, $components, $data, $actions);
    }

    /**
     * Mark the action disabled, so the mass-action menu drops it, when the admin lacks the resource.
     *
     * An action with no `aclResource` is left as it is: nothing says it needs a grant.
     *
     * @return void
     */
    public function prepare(): void
    {
        $resource = (string) $this->getData('aclResource');
        if ($resource !== '' && !$this->authorization->isAllowed($resource)) {
            $config                  = (array) $this->getData('config');
            $config['actionDisable'] = true;
            $this->setData('config', $config);
        }

        parent::prepare();
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * Edit and Delete links for each row of the grid.
 *
 * Delete is left out for an admin without the delete grant, and goes through POST (with the form
 * key) like every write.
 */
class RedirectActions extends Column
{
    private const URL_EDIT   = 'mageos_redirect/redirect/edit';
    private const URL_DELETE = 'mageos_redirect/redirect/delete';

    /**
     * @param ContextInterface $context
     * @param UiComponentFactory $uiComponentFactory
     * @param UrlInterface $urlBuilder
     * @param AuthorizationInterface $authorization
     * @param mixed[] $components
     * @param mixed[] $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly AuthorizationInterface $authorization,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * Add the links to each row.
     *
     * @param mixed[] $dataSource
     * @return mixed[]
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $name      = (string) $this->getData('name');
        $mayDelete = $this->authorization->isAllowed('MageOS_Redirect::redirect_delete');
        foreach ($dataSource['data']['items'] as &$item) {
            if (empty($item[RedirectInterface::REDIRECT_ID])) {
                continue;
            }
            $redirectId = (int) $item[RedirectInterface::REDIRECT_ID];

            $item[$name]['edit'] = [
                'href'  => $this->urlBuilder->getUrl(self::URL_EDIT, ['redirect_id' => $redirectId]),
                'label' => (string) __('Edit'),
            ];
            if ($mayDelete) {
                $item[$name]['delete'] = [
                    'href'    => $this->urlBuilder->getUrl(self::URL_DELETE, ['redirect_id' => $redirectId]),
                    'label'   => (string) __('Delete'),
                    'confirm' => [
                        'title'   => (string) __('Delete redirect'),
                        'message' => (string) __('Are you sure you want to delete this redirect?'),
                    ],
                    // Deletes go through POST, so the backend's form-key check applies.
                    'post'    => true,
                ];
            }
        }

        return $dataSource;
    }
}

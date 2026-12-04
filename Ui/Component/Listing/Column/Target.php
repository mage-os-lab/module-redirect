<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Redirect\Api\Data\RedirectInterface;

/**
 * The grid's Target column: where a rule sends visitors, in one cell.
 *
 * A URL rule shows its target path; a product, category or CMS page rule shows the kind and ID; a
 * 410 rule, which has no target, says so. The cell is plain text: the grid prints it with a text
 * binding, so a target path holding markup is shown as typed, never run. The column's filter still
 * works on the stored `target_path`.
 */
class Target extends Column
{
    /**
     * Replace each row's target path with the text for its cell.
     *
     * @param mixed[] $dataSource
     * @return mixed[]
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $name = (string) $this->getData('name');
        foreach ($dataSource['data']['items'] as &$item) {
            $item[$name] = $this->describe($item);
        }

        return $dataSource;
    }

    /**
     * The target of one row.
     *
     * @param mixed[] $item
     * @return string
     */
    private function describe(array $item): string
    {
        if ((int) ($item[RedirectInterface::REDIRECT_TYPE] ?? 0) === 410) {
            return (string) __('(none: 410 Gone)');
        }

        return match ((string) ($item[RedirectInterface::TARGET_TYPE] ?? '')) {
            RedirectInterface::TARGET_TYPE_PRODUCT => (string) __(
                'Product ID %1',
                (int) ($item[RedirectInterface::TARGET_ENTITY_ID] ?? 0)
            ),
            RedirectInterface::TARGET_TYPE_CATEGORY => (string) __(
                'Category ID %1',
                (int) ($item[RedirectInterface::TARGET_ENTITY_ID] ?? 0)
            ),
            RedirectInterface::TARGET_TYPE_CMS_PAGE => (string) __(
                'CMS page ID %1',
                (int) ($item[RedirectInterface::TARGET_ENTITY_ID] ?? 0)
            ),
            default => (string) ($item[RedirectInterface::TARGET_PATH] ?? ''),
        };
    }
}

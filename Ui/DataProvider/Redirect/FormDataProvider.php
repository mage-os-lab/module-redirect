<?php

declare(strict_types=1);

namespace MageOS\Redirect\Ui\DataProvider\Redirect;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Ui\DataProvider\AbstractDataProvider;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Controller\Adminhtml\Redirect\Save;
use MageOS\Redirect\Model\Redirect\StoredFlags;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;

/**
 * Supplies the form with the rule being edited, or with what a refused save posted.
 *
 * The form has one field per entity target type (product ID, category, CMS page) because each is a
 * different control; the rule stores one `target_entity_id`. The ID is put in the field of the
 * rule's target type here, and Save reads the same fields back.
 */
class FormDataProvider extends AbstractDataProvider
{
    /**
     * The form field of each entity target type.
     */
    private const ENTITY_FIELDS = [
        RedirectInterface::TARGET_TYPE_PRODUCT  => 'target_product_id',
        RedirectInterface::TARGET_TYPE_CATEGORY => 'target_category_id',
        RedirectInterface::TARGET_TYPE_CMS_PAGE => 'target_cms_page_id',
    ];

    /**
     * The form field holding the confirmation of an invalid stored on/off flag (read by Save).
     */
    public const CONFIRMATION_FIELD = 'flags_confirmed';

    /**
     * @var array<int|string, mixed>|null
     */
    private ?array $loadedData = null;

    /**
     * @param string $name
     * @param string $primaryFieldName
     * @param string $requestFieldName
     * @param CollectionFactory $collectionFactory
     * @param DataPersistorInterface $dataPersistor
     * @param RequestInterface $request The rule being edited is named in it
     * @param StoredFlags $storedFlags Finds a stored on/off flag that holds neither 0 nor 1
     * @param mixed[] $meta
     * @param mixed[] $data
     */
    public function __construct(
        string $name,
        string $primaryFieldName,
        string $requestFieldName,
        private readonly CollectionFactory $collectionFactory,
        private readonly DataPersistorInterface $dataPersistor,
        private readonly RequestInterface $request,
        private readonly StoredFlags $storedFlags,
        array $meta = [],
        array $data = []
    ) {
        parent::__construct($name, $primaryFieldName, $requestFieldName, $meta, $data);
        $this->collection = $collectionFactory->create();
    }

    /**
     * The form's meta, with the confirmation box and its notice switched on for a rule that needs them.
     *
     * "Active" and "Only When Not Found" are toggles, which can't show a stored value other than 0 or 1.
     * When the rule being edited holds one, the notice says which and what it holds, and the confirmation
     * box appears and is required; Save refuses the rule without it. Nothing changes for a new rule or for
     * valid values. The rule is read here by the request's ID, on a collection of its own: the form
     * component asks for meta before it filters the data collection by that ID.
     *
     * @return mixed[]
     */
    public function getMeta()
    {
        $meta       = parent::getMeta();
        $redirectId = (int) $this->request->getParam($this->getRequestFieldName());
        if ($redirectId < 1) {
            return $meta;
        }

        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter(RedirectInterface::REDIRECT_ID, ['eq' => $redirectId]);
        foreach ($collection->getItems() as $redirect) {
            $invalid = $this->storedFlags->invalid($redirect->getData());
            if ($invalid !== []) {
                $meta['main']['children'][self::CONFIRMATION_FIELD]['arguments']['data']['config'] = [
                    'visible' => true,
                    'notice'  => $this->storedFlags->notice($invalid),
                ];
            }
        }

        return $meta;
    }

    /**
     * Form data keyed by rule ID, with what a refused save posted put back on top.
     *
     * Magento\Ui\Component\Form looks a record up under the ID in the request, and a new rule, which
     * has none, under ''. What a refused save posted goes under the same key, so the form shows what
     * was typed with the messages that refused it.
     *
     * @return array<int|string, mixed>
     */
    public function getData(): array
    {
        if ($this->loadedData !== null) {
            return $this->loadedData;
        }

        $this->loadedData = [];
        foreach ($this->collection->getItems() as $redirect) {
            $row = $redirect->getData();
            $this->loadedData[(int) ($row[RedirectInterface::REDIRECT_ID] ?? 0)] = $this->formFields($row);
        }

        $persisted = $this->dataPersistor->get(Save::PERSISTOR_KEY);
        if (!empty($persisted) && \is_array($persisted)) {
            $redirectId = (int) ($persisted['redirect_id'] ?? 0);
            $this->loadedData[$redirectId > 0 ? $redirectId : ''] = $persisted;
            $this->dataPersistor->clear(Save::PERSISTOR_KEY);
        }

        return $this->loadedData;
    }

    /**
     * A stored rule as the form's fields.
     *
     * @param mixed[] $row
     * @return mixed[]
     */
    private function formFields(array $row): array
    {
        $field = self::ENTITY_FIELDS[(string) ($row[RedirectInterface::TARGET_TYPE] ?? '')] ?? null;
        $id    = $row[RedirectInterface::TARGET_ENTITY_ID] ?? null;
        if ($field !== null && $id !== null) {
            // A string, as the select and the category tree compare option values as strings.
            $row[$field] = (string) $id;
        }

        return $row;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Controller\Adminhtml\Redirect;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectInterfaceFactory;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Config\Source\RedirectType;
use MageOS\Redirect\Model\Config\Source\TargetType;
use MageOS\Redirect\Model\Redirect\StoredFlags;
use MageOS\Redirect\Ui\Message\ErrorList;

/**
 * Save the rule the form posted.
 *
 * This controller only turns posted text into the Data interface's types. It validates nothing: the
 * repository runs Redirect\Validator, the one validation REST, import and the CLI share, and every
 * problem it reports is shown. A value that cannot be converted is passed on as something the
 * Validator refuses, never as a harmless default (a non-numeric store view ID would otherwise read
 * as 0, "all store views").
 *
 * Posted fields (flat, as the form's data source posts them): redirect_id, request_path,
 * target_type, target_path, target_product_id, target_category_id, target_cms_page_id (the one
 * matching target_type is used; target_entity_id is accepted too, for scripted posts),
 * redirect_type, not_found_only, is_active, store_ids[], sort_order, expires_at, comment. `hits`,
 * `last_hit_at` and `source` are never read: the first two are read-only, and a rule keeps its source.
 *
 * A rule whose stored redirect type is not one the form offers (a 303 written into the database by
 * hand) is opened with the type select empty, so an unchanged save posts no type; that save is
 * refused, naming the types the form offers, rather than rewriting the rule's type to the first
 * option or keeping a code the validator refuses on every save path.
 */
class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Redirect::redirect_save';

    public const PERSISTOR_KEY = 'mageos_redirect';

    /**
     * The form field holding the entity ID for each entity target type.
     */
    private const ENTITY_FIELDS = [
        RedirectInterface::TARGET_TYPE_PRODUCT  => 'target_product_id',
        RedirectInterface::TARGET_TYPE_CATEGORY => 'target_category_id',
        RedirectInterface::TARGET_TYPE_CMS_PAGE => 'target_cms_page_id',
    ];

    /**
     * @param Context $context
     * @param RedirectRepositoryInterface $redirectRepository
     * @param RedirectInterfaceFactory $redirectFactory
     * @param DataPersistorInterface $dataPersistor
     * @param ErrorList $errorList
     * @param RedirectType $redirectTypes The types the form offers, for the refusal that names them
     * @param StoredFlags $storedFlags Finds a stored on/off flag that holds neither 0 nor 1
     * @param TargetType $targetTypes The target types the form offers, for the refusal that names them
     */
    public function __construct(
        Context $context,
        private readonly RedirectRepositoryInterface $redirectRepository,
        private readonly RedirectInterfaceFactory $redirectFactory,
        private readonly DataPersistorInterface $dataPersistor,
        private readonly ErrorList $errorList,
        private readonly RedirectType $redirectTypes,
        private readonly StoredFlags $storedFlags,
        private readonly TargetType $targetTypes
    ) {
        parent::__construct($context);
    }

    /**
     * Save, then go to the grid, or back to the form with `back` or after a refusal.
     *
     * A refusal keeps what was typed (data persistor) and shows every message of the Validator.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $data    = $request->getPostValue();
        if (empty($data) || !\is_array($data)) {
            return $resultRedirect->setPath('*/*/');
        }

        $redirectId = (int) ($data['redirect_id'] ?? 0);
        $back       = $redirectId !== 0 ? ['redirect_id' => $redirectId] : [];
        try {
            $redirect = $redirectId !== 0
                ? $this->redirectRepository->getById($redirectId)
                : $this->redirectFactory->create();
            $this->assertTypeChosen($redirect, $data);
            $this->assertTargetTypeChosen($redirect, $data);
            $this->assertFlagsConfirmed($redirect, $data);
            $this->populate($redirect, $data);
            $saved = $this->redirectRepository->save($redirect);
            $this->messageManager->addSuccessMessage((string) __('The redirect has been saved.'));
            $this->dataPersistor->clear(self::PERSISTOR_KEY);
            if ($request->getParam('back') !== null) {
                return $resultRedirect->setPath('*/*/edit', ['redirect_id' => $saved->getRedirectId()]);
            }

            return $resultRedirect->setPath('*/*/');
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage((string) __('This redirect no longer exists.'));

            return $resultRedirect->setPath('*/*/');
        } catch (LocalizedException $exception) {
            foreach ($this->errorList->of($exception) as $message) {
                $this->messageManager->addErrorMessage($message);
            }
        } catch (\Exception $exception) {
            $this->messageManager->addExceptionMessage(
                $exception,
                (string) __('Something went wrong while saving the redirect.')
            );
        }
        $this->dataPersistor->set(self::PERSISTOR_KEY, $data);

        return $resultRedirect->setPath('*/*/edit', $back);
    }

    /**
     * Put the posted fields on the rule, converted to the Data interface's types.
     *
     * @param RedirectInterface $redirect
     * @param mixed[] $data
     * @return void
     */
    private function populate(RedirectInterface $redirect, array $data): void
    {
        $targetType = (string) ($data['target_type'] ?? RedirectInterface::TARGET_TYPE_URL);
        $isUrl      = $targetType === RedirectInterface::TARGET_TYPE_URL;

        $redirect->setRequestPath((string) ($data['request_path'] ?? ''));
        $redirect->setTargetType($targetType);
        // The fields of the types not chosen stay in the posted form (hidden, not removed), so only
        // the chosen type's is stored.
        $redirect->setTargetPath($isUrl ? (string) ($data['target_path'] ?? '') : null);
        $redirect->setTargetEntityId($isUrl ? null : $this->entityId($targetType, $data));
        $redirect->setRedirectType((int) ($data['redirect_type'] ?? 0));
        $redirect->setNotFoundOnly((bool) (int) ($data['not_found_only'] ?? 0));
        $redirect->setIsActive((bool) (int) ($data['is_active'] ?? 0));
        $redirect->setStoreIds($this->storeIds($data['store_ids'] ?? []));
        $sortOrder = trim((string) ($data['sort_order'] ?? ''));
        if ($sortOrder !== '') {
            // -1, not 0, for a non-number: 0 is a real priority, and -1 is refused by the Validator.
            $redirect->setSortOrder(preg_match('/^\d+$/', $sortOrder) === 1 ? (int) $sortOrder : -1);
        }
        $redirect->setExpiresAt($this->expiresAt((string) ($data['expires_at'] ?? '')));
        $comment = trim((string) ($data['comment'] ?? ''));
        $redirect->setComment($comment === '' ? null : $comment);
    }

    /**
     * Refuse the save of a rule holding a redirect type the form doesn't offer, when none was chosen.
     *
     * The form opens such a rule (a 303 written into the database by hand) with the select empty, and
     * an unchanged save then posts no type. Saving it anyway would either keep a code the validator
     * refuses on every save path, or rewrite it as something nobody chose, so the person is told to
     * choose, with the types the form offers named by their labels.
     *
     * @param RedirectInterface $stored The rule as loaded, or a new rule
     * @param mixed[] $data
     * @throws LocalizedException
     * @return void
     */
    private function assertTypeChosen(RedirectInterface $stored, array $data): void
    {
        $type = $stored->getRedirectType();
        if ($stored->getRedirectId() === null
            || \in_array($type, RedirectInterface::REDIRECT_TYPES, true)
            || trim((string) ($data['redirect_type'] ?? '')) !== ''
        ) {
            return;
        }

        throw new LocalizedException(__(
            'This rule holds a hand-written redirect type, %1, which cannot be saved from here. Choose one of the'
            . ' Redirect Types the form offers: %2.',
            $type,
            implode(', ', array_column($this->redirectTypes->toOptionArray(), 'label'))
        ));
    }

    /**
     * Refuse the save of a rule with no target type chosen.
     *
     * The form's "Redirect To" select opens empty for a rule whose stored type is not one it offers, and is
     * required, so a browser stops an unchanged save; this refuses the same save for a post that skips the
     * browser. A new rule that posts no target type at all keeps the default, a URL; an empty one, or no
     * type for a rule that exists, is refused rather than becoming a URL nobody chose.
     *
     * @param RedirectInterface $stored The rule as loaded, or a new rule
     * @param mixed[] $data
     * @throws LocalizedException
     * @return void
     */
    private function assertTargetTypeChosen(RedirectInterface $stored, array $data): void
    {
        $posted = \array_key_exists('target_type', $data) ? trim((string) $data['target_type']) : null;
        if ($posted === null ? $stored->getRedirectId() === null : $posted !== '') {
            return;
        }

        throw new LocalizedException(__(
            'Choose where the rule redirects to: one of %1.',
            implode(', ', array_column($this->targetTypes->toOptionArray(), 'label'))
        ));
    }

    /**
     * Refuse the save of a rule holding an on/off flag that is neither 0 nor 1, until it is confirmed.
     *
     * A toggle can't show such a value, and a server can't tell an untouched toggle from one set on
     * purpose, so the form shows a confirmation box for this case only, and the save is refused without it.
     * A confirmed save writes the posted toggles, which are always 0 or 1.
     *
     * @param RedirectInterface $stored The rule as loaded, or a new rule
     * @param mixed[] $data
     * @throws LocalizedException
     * @return void
     */
    private function assertFlagsConfirmed(RedirectInterface $stored, array $data): void
    {
        if ($stored->getRedirectId() === null || !$stored instanceof DataObject) {
            return;
        }
        $invalid = $this->storedFlags->invalid($stored->getData());
        if ($invalid === [] || (int) ($data['flags_confirmed'] ?? 0) === 1) {
            return;
        }

        throw new LocalizedException($this->storedFlags->refusal($invalid));
    }

    /**
     * The entity ID posted for the chosen entity target type; null when none was posted.
     *
     * @param string $targetType
     * @param mixed[] $data
     * @return int|null
     */
    private function entityId(string $targetType, array $data): ?int
    {
        $field = self::ENTITY_FIELDS[$targetType] ?? null;
        $value = ($field !== null ? ($data[$field] ?? null) : null) ?? $data['target_entity_id'] ?? '';
        if ($value === '') {
            return null;
        }

        // 0 for a non-number: the Validator refuses an entity target without an ID >= 1.
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Store view IDs from the multiselect.
     *
     * @param mixed $posted
     * @return int[]
     */
    private function storeIds(mixed $posted): array
    {
        $storeIds = [];
        foreach ((array) $posted as $value) {
            // -1, not 0, for a non-number: 0 means "all store views", and -1 is refused by the
            // Validator as not being a store view.
            $storeIds[] = is_numeric($value) ? (int) $value : -1;
        }

        return $storeIds;
    }

    /**
     * The expiry as the Data interface wants it: UTC `Y-m-d H:i:s`, or null for never.
     *
     * The form's date field shows the admin's time zone but posts an ISO 8601 time in UTC (core's date
     * element converts before it posts, as for core's own date-time fields); a scripted post
     * may send `Y-m-d H:i:s`. Text that is neither is passed on as typed, for the Validator to refuse
     * with the field's name.
     *
     * @param string $posted
     * @return string|null
     */
    private function expiresAt(string $posted): ?string
    {
        $posted = trim($posted);
        if ($posted === '') {
            return null;
        }

        // Only these two shapes are converted. PHP's own parser would also take "tomorrow" or "+1
        // week", which is not what a posted date is.
        $shape = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/';
        if (preg_match($shape, $posted) !== 1) {
            return $posted;
        }

        try {
            $time = new \DateTimeImmutable($posted, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return $posted;
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model;

use Magento\Framework\Api\ExtensionAttribute\JoinProcessorInterface;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectSearchResultsInterface;
use MageOS\Redirect\Api\Data\RedirectSearchResultsInterfaceFactory;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Validator;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use Psr\Log\LoggerInterface;

/**
 * Reads and writes redirect rules: the service contract behind REST, the admin and the importer.
 *
 * Every save runs Redirect\Validator first; the resource model then derives the stored path, the
 * store links and the timestamps, and refuses a duplicate. Field problems and duplicates are
 * InputExceptions naming the field (REST answers 400); a database failure is a
 * CouldNotSaveException or CouldNotDeleteException with a generic message, the cause kept as the
 * previous exception and written to the log.
 *
 * A rule with an ID that was never loaded — what REST builds from a PUT body — is applied onto the
 * stored rule, as core's CMS repositories do: the fields it carries change, the others keep their
 * stored values, and validation sees the whole rule.
 */
class RedirectRepository implements RedirectRepositoryInterface
{
    /**
     * @param RedirectFactory $redirectFactory
     * @param RedirectResource $resource
     * @param CollectionFactory $collectionFactory
     * @param RedirectSearchResultsInterfaceFactory $searchResultsFactory
     * @param CollectionProcessorInterface $collectionProcessor
     * @param JoinProcessorInterface $extensionAttributesJoinProcessor
     * @param Validator $validator
     * @param PathNormaliser $pathNormaliser
     * @param LoggerInterface $logger Where a database failure's cause goes, instead of into the message
     */
    public function __construct(
        private readonly RedirectFactory $redirectFactory,
        private readonly RedirectResource $resource,
        private readonly CollectionFactory $collectionFactory,
        private readonly RedirectSearchResultsInterfaceFactory $searchResultsFactory,
        private readonly CollectionProcessorInterface $collectionProcessor,
        private readonly JoinProcessorInterface $extensionAttributesJoinProcessor,
        private readonly Validator $validator,
        private readonly PathNormaliser $pathNormaliser,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function save(RedirectInterface $redirect): RedirectInterface
    {
        $redirect = $this->withStoredFields($this->model($redirect));
        $this->validator->validate($redirect, $this->storedStateIfSwitchedOff($redirect));

        try {
            $this->resource->save($redirect);
        } catch (InputException | NoSuchEntityException $e) {
            // A duplicate or a vanished ID: the caller's to fix, so it keeps its own type and message.
            throw $e;
        } catch (\Exception $e) {
            // The cause goes to the log and stays as the previous exception; the message is what REST
            // returns to its client, and a database's own error text (table, column or key names)
            // is not for them.
            $this->logger->error(
                'MageOS_Redirect: could not save redirect rule ' . ($redirect->getRedirectId() ?? '(new)') . ': '
                . $e->getMessage(),
                ['exception' => $e]
            );
            throw new CouldNotSaveException(__('Could not save the redirect rule.'), $e);
        }

        return $redirect;
    }

    /**
     * The rule as stored, when this save switches it off: the one case the validator needs it for.
     *
     * Only a rule that is being saved inactive and holds an expiry date can be affected (a save that
     * only switches an expired rule off is allowed through, §6.11), so any other save costs no read.
     *
     * @param Redirect $redirect
     * @return RedirectInterface|null Null for a new rule, one saved active or without an expiry, or an
     *                                ID no rule has (the save then fails on its own)
     */
    private function storedStateIfSwitchedOff(Redirect $redirect): ?RedirectInterface
    {
        $redirectId = $redirect->getRedirectId();
        if ($redirectId === null || $redirect->getIsActive() || $redirect->getExpiresAt() === null) {
            return null;
        }
        try {
            return $this->getById($redirectId);
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /**
     * @inheritdoc
     */
    public function getById(int $redirectId): RedirectInterface
    {
        $redirect = $this->redirectFactory->create();
        $this->resource->load($redirect, $redirectId);
        if ($redirect->getRedirectId() === null) {
            throw NoSuchEntityException::singleField(RedirectInterface::REDIRECT_ID, $redirectId);
        }

        return $redirect;
    }

    /**
     * @inheritdoc
     *
     * Extension attributes declared with a `<join>` are joined first, so their columns can be
     * filtered and sorted on like the rule's own; `hits`, `last_hit_at` and `store_id` work the same
     * way (ResourceModel\Redirect\Collection).
     */
    public function getList(SearchCriteriaInterface $searchCriteria): RedirectSearchResultsInterface
    {
        $collection = $this->collectionFactory->create();
        $this->extensionAttributesJoinProcessor->process($collection, RedirectInterface::class);
        $this->collectionProcessor->process($searchCriteria, $collection);

        /** @var RedirectInterface[] $items The collection is built on Model\Redirect. */
        $items = array_values($collection->getItems());

        $searchResults = $this->searchResultsFactory->create();
        $searchResults->setSearchCriteria($searchCriteria);
        $searchResults->setItems($items);
        $searchResults->setTotalCount($collection->getSize());

        return $searchResults;
    }

    /**
     * @inheritdoc
     */
    public function delete(RedirectInterface $redirect): bool
    {
        if (!$redirect instanceof Redirect) {
            throw new CouldNotDeleteException(__(
                'Could not delete the redirect rule: it must be a %1, which the resource model stores.',
                Redirect::class
            ));
        }

        try {
            $this->resource->delete($redirect);
        } catch (\Exception $e) {
            $this->logger->error(
                'MageOS_Redirect: could not delete redirect rule ' . ($redirect->getRedirectId() ?? '(new)') . ': '
                . $e->getMessage(),
                ['exception' => $e]
            );
            throw new CouldNotDeleteException(__('Could not delete the redirect rule.'), $e);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function deleteById(int $redirectId): bool
    {
        return $this->delete($this->getById($redirectId));
    }

    /**
     * @inheritdoc
     *
     * The lookup is the one uniqueness uses (ResourceModel\Redirect::findRedirectIdsByPath()), on
     * the path as it would be stored, so a path that differs only in slashes or query order finds
     * the same rule. Fields the given rule doesn't carry keep their stored values on an update.
     */
    public function saveByPath(RedirectInterface $redirect): RedirectInterface
    {
        $redirect = $this->model($redirect);
        $redirect->setRedirectId(null);

        $matches = $this->resource->findRedirectIdsByPath(
            $this->pathNormaliser->normalise($redirect->getRequestPath()),
            $redirect->getSource(),
            $redirect->getStoreIds()
        );
        if (\count($matches) > 1) {
            throw new InputException(__(
                'The "request_path" "%1" with "source" "%2" belongs to more than one rule in the given'
                . ' "store_ids": rules %3. Send stores that only one of them covers, or update each'
                . ' rule by its ID.',
                $redirect->getRequestPath(),
                $redirect->getSource(),
                implode(', ', array_keys($matches))
            ));
        }
        if ($matches === []) {
            return $this->save($redirect);
        }

        $stored = $this->model($this->getById((int) array_key_first($matches)));
        $fields = $redirect->getData();
        unset($fields[RedirectInterface::REDIRECT_ID]);
        $stored->addData($fields);

        return $this->save($stored);
    }

    /**
     * @inheritdoc
     *
     * Uniqueness allows one rule per path, store view and source, so one rule at most covers the
     * store view; were there more (rows written past the resource model), each loses it.
     */
    public function deleteByPath(
        string $requestPath,
        int $storeId,
        string $source = RedirectInterface::SOURCE_MANUAL
    ): bool {
        $matches = $this->resource->findRedirectIdsByPath(
            $this->pathNormaliser->normalise($requestPath),
            $source,
            [$storeId]
        );
        if ($matches === []) {
            throw new NoSuchEntityException(__(
                'No redirect rule has the "request_path" "%1" with "source" "%2" in store %3.',
                $requestPath,
                $source,
                $storeId
            ));
        }

        foreach (array_keys($matches) as $redirectId) {
            $redirect  = $this->model($this->getById($redirectId));
            $remaining = array_values(array_diff($redirect->getStoreIds(), [$storeId]));
            if ($remaining === []) {
                $this->delete($redirect);
                continue;
            }

            $redirect->setStoreIds($remaining);
            try {
                // Straight to the resource model, past the validator: dropping a store view changes
                // nothing it checks but store_ids, which stays non-empty. Validating would refuse
                // the removal from a rule whose expires_at has passed (the expiry job deactivates
                // rules but keeps the date), so such a rule could never be withdrawn store by store.
                $this->resource->save($redirect);
            } catch (\Exception $e) {
                $this->logger->error(
                    'MageOS_Redirect: could not remove store view ' . $storeId . ' from redirect rule '
                    . $redirectId . ': ' . $e->getMessage(),
                    ['exception' => $e]
                );
                throw new CouldNotDeleteException(
                    __('Could not remove store %1 from redirect rule %2.', $storeId, $redirectId),
                    $e
                );
            }
        }

        return true;
    }

    /**
     * A rule with an ID that was never loaded, applied onto the stored rule; otherwise the rule.
     *
     * REST builds a fresh rule from a PUT body, holding only the fields sent. Applied onto the
     * stored one, the absent fields keep their values, and the validator sees the whole rule rather
     * than refusing fields the client meant to leave alone.
     *
     * @param Redirect $redirect
     * @throws NoSuchEntityException The ID is set but no rule has it
     * @return Redirect
     */
    private function withStoredFields(Redirect $redirect): Redirect
    {
        $redirectId = $redirect->getRedirectId();
        if ($redirectId === null || $redirect->getOrigData() !== null) {
            return $redirect;
        }

        $stored = $this->model($this->getById($redirectId));
        $stored->addData($redirect->getData());

        return $stored;
    }

    /**
     * The rule as the model the resource model stores.
     *
     * @param RedirectInterface $redirect
     * @throws CouldNotSaveException Another implementation of the interface, which can't be stored
     * @return Redirect
     */
    private function model(RedirectInterface $redirect): Redirect
    {
        if (!$redirect instanceof Redirect) {
            throw new CouldNotSaveException(__(
                'Could not save the redirect rule: it must be a %1, which the resource model stores.',
                Redirect::class
            ));
        }

        return $redirect;
    }
}

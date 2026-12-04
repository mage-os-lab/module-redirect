<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Import;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\RedirectFactory;

/**
 * Turns an import row into a rule: a new one, one updated in place, or just one to validate.
 *
 * The one place that maps row fields onto the rule's, so the validation, the create and the update
 * can't disagree about what a row means.
 */
class RuleBuilder
{
    /**
     * @param RedirectFactory $redirectFactory
     */
    public function __construct(
        private readonly RedirectFactory $redirectFactory
    ) {
    }

    /**
     * A new, unsaved rule with the row's fields.
     *
     * @param Row $row
     * @return RedirectInterface
     */
    public function build(Row $row): RedirectInterface
    {
        $rule = $this->redirectFactory->create();
        $this->apply($rule, $row);

        return $rule;
    }

    /**
     * Put the row's fields on a rule. Hits, timestamps and the ID are the rule's own and stay.
     *
     * @param RedirectInterface $rule
     * @param Row $row
     * @return void
     */
    public function apply(RedirectInterface $rule, Row $row): void
    {
        $rule->setRequestPath($row->requestPath);
        $rule->setTargetType($row->targetType);
        $rule->setTargetPath($row->targetPath);
        $rule->setTargetEntityId($row->targetEntityId);
        $rule->setRedirectType($row->redirectType);
        $rule->setNotFoundOnly($row->notFoundOnly);
        $rule->setIsActive($row->isActive);
        $rule->setExpiresAt($row->expiresAt);
        $rule->setSource($row->source);
        $rule->setSortOrder($row->sortOrder);
        $rule->setComment($row->comment);
        $rule->setStoreIds($row->storeIds);
    }

    /**
     * Whether applying the row would change the stored rule.
     *
     * An import that finds nothing to change writes nothing, so a re-import of an unchanged export
     * leaves the rules' update times and the change event alone.
     *
     * @param RedirectInterface $rule
     * @param Row $row
     * @return bool
     */
    public function differs(RedirectInterface $rule, Row $row): bool
    {
        $stored = $rule->getStoreIds();
        sort($stored);

        return $rule->getRequestPath() !== $row->normalisedPath
            || $rule->getTargetType() !== $row->targetType
            || $rule->getTargetPath() !== $row->targetPath
            || $rule->getTargetEntityId() !== $row->targetEntityId
            || $rule->getRedirectType() !== $row->redirectType
            || $rule->getNotFoundOnly() !== $row->notFoundOnly
            || $rule->getIsActive() !== $row->isActive
            || $rule->getExpiresAt() !== $row->expiresAt
            || $rule->getSource() !== $row->source
            || $rule->getSortOrder() !== $row->sortOrder
            || $rule->getComment() !== $row->comment
            || $stored !== $row->storeIds;
    }
}

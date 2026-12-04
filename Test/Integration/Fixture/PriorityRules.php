<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;

/**
 * Helpers for the Phase 3b acceptance tests (PLAN-I §9): rules with a priority, and the one write
 * that no save path offers, a 303 put straight into a rule's row.
 *
 * Needs ManagesRules in the using class.
 */
trait PriorityRules
{
    /**
     * Save a rule through the repository with a priority; null leaves the priority unset, so the
     * module's default applies.
     *
     * @param array<string, mixed> $data See ManagesRules::newRule()
     * @param int|null $sortOrder
     * @return RedirectInterface The saved rule
     */
    protected function priorityRule(array $data, ?int $sortOrder): RedirectInterface
    {
        $rule = $this->newRule($data);
        if ($sortOrder !== null) {
            $rule->setSortOrder($sortOrder);
        }
        $saved = $this->rules()->save($rule);
        $this->keepRule((int) $saved->getRedirectId());

        return $saved;
    }

    /**
     * Write a redirect type into a rule's row directly, as an admin user with database access
     * would: the test setup for a hand-written 303 (PLAN-I §9, item 2). Then the rule cache is
     * cleaned, as the change event would have done for a save.
     *
     * @param int $redirectId
     * @param int $redirectType
     * @return void
     */
    protected function writeRedirectTypeDirectly(int $redirectId, int $redirectType): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName(RedirectResource::MAIN_TABLE),
            [RedirectInterface::REDIRECT_TYPE => $redirectType],
            ['redirect_id = ?' => $redirectId]
        );
        $this->cleanRuleCache();
    }

    /**
     * Messages of one type in the session, as text.
     *
     * @param string $type
     * @return string[]
     */
    protected function sessionMessageTexts(string $type): array
    {
        $manager = Bootstrap::getObjectManager()->get(\Magento\Framework\Message\ManagerInterface::class);
        $texts   = [];
        foreach ($manager->getMessages(false)->getItemsByType($type) as $message) {
            $texts[] = (string) $message->getText();
        }

        return $texts;
    }
}

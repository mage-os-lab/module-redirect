<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;

/**
 * Rules for the acceptance tests, made and removed only through the repository (no SQL in tests).
 *
 * Tests with database isolation off commit their rules, so the commit events run as they do for a
 * merchant; every rule a test makes is deleted again in its tearDown(), through the repository, so
 * the change events clean what the rule left behind.
 *
 * The "Redirect Rules" cache type is cleaned before a test: a test elsewhere in the suite that saved
 * rules inside its own rolled-back transaction never committed, so no change event ever cleaned the
 * compiled patterns it left there. Cleaning it gives each test a known start; the tests that are
 * about invalidation warm the cache themselves and then change a rule.
 */
trait ManagesRules
{
    /**
     * IDs of the rules this test saved.
     *
     * @var int[]|null
     */
    private ?array $ruleIds = [];

    /**
     * Build a rule from REST-shaped data, without saving it.
     *
     * Defaults: an active always-apply 301 to a URL, for all store views (store_ids [0]), source manual.
     * A key that is absent is not set at all, so a test can leave a required field out.
     *
     * @param array<string, mixed> $data
     * @return RedirectInterface
     */
    protected function newRule(array $data): RedirectInterface
    {
        $data += [
            RedirectInterface::TARGET_TYPE    => RedirectInterface::TARGET_TYPE_URL,
            RedirectInterface::REDIRECT_TYPE  => 301,
            RedirectInterface::NOT_FOUND_ONLY => false,
            RedirectInterface::IS_ACTIVE      => true,
            RedirectInterface::STORE_IDS      => [0],
            RedirectInterface::SOURCE         => RedirectInterface::SOURCE_MANUAL,
        ];

        /** @var RedirectInterface $rule */
        $rule = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        if (\array_key_exists(RedirectInterface::REQUEST_PATH, $data)) {
            $rule->setRequestPath((string) $data[RedirectInterface::REQUEST_PATH]);
        }
        $rule->setTargetType((string) $data[RedirectInterface::TARGET_TYPE]);
        if (\array_key_exists(RedirectInterface::TARGET_PATH, $data)) {
            $rule->setTargetPath($data[RedirectInterface::TARGET_PATH] === null
                ? null
                : (string) $data[RedirectInterface::TARGET_PATH]);
        }
        if (\array_key_exists(RedirectInterface::TARGET_ENTITY_ID, $data)) {
            $rule->setTargetEntityId($data[RedirectInterface::TARGET_ENTITY_ID] === null
                ? null
                : (int) $data[RedirectInterface::TARGET_ENTITY_ID]);
        }
        $rule->setRedirectType((int) $data[RedirectInterface::REDIRECT_TYPE]);
        $rule->setNotFoundOnly((bool) $data[RedirectInterface::NOT_FOUND_ONLY]);
        $rule->setIsActive((bool) $data[RedirectInterface::IS_ACTIVE]);
        if ($data[RedirectInterface::STORE_IDS] !== null) {
            $rule->setStoreIds(array_map('intval', (array) $data[RedirectInterface::STORE_IDS]));
        }
        $rule->setSource((string) $data[RedirectInterface::SOURCE]);
        if (\array_key_exists(RedirectInterface::SORT_ORDER, $data)) {
            $rule->setSortOrder((int) $data[RedirectInterface::SORT_ORDER]);
        }
        if (\array_key_exists(RedirectInterface::EXPIRES_AT, $data)) {
            $rule->setExpiresAt($data[RedirectInterface::EXPIRES_AT] === null
                ? null
                : (string) $data[RedirectInterface::EXPIRES_AT]);
        }
        if (\array_key_exists(RedirectInterface::COMMENT, $data)) {
            $rule->setComment($data[RedirectInterface::COMMENT] === null
                ? null
                : (string) $data[RedirectInterface::COMMENT]);
        }

        return $rule;
    }

    /**
     * Save a rule through the repository and remember it for tearDown().
     *
     * @param array<string, mixed> $data See newRule()
     * @return RedirectInterface The saved rule, with its ID
     */
    protected function rule(array $data): RedirectInterface
    {
        $saved = $this->rules()->save($this->newRule($data));
        $this->keepRule((int) $saved->getRedirectId());

        return $saved;
    }

    /**
     * Remember a rule made some other way (by path, import), so tearDown() deletes it.
     *
     * @param int $redirectId
     * @return void
     */
    protected function keepRule(int $redirectId): void
    {
        $this->ruleIds[] = $redirectId;
    }

    /**
     * Delete every rule this test saved; one already gone is fine.
     *
     * @return void
     */
    protected function deleteRules(): void
    {
        $repository = $this->rules();
        foreach (array_unique($this->ruleIds ?? []) as $redirectId) {
            try {
                $repository->deleteById($redirectId);
            } catch (NoSuchEntityException) {
                // The test deleted it itself.
            }
        }
        $this->ruleIds = [];
    }

    /**
     * Delete every rule whose request path starts with the prefix, however it was made.
     *
     * A safety net for rules a test made indirectly (by path, by import), whose IDs it may not have.
     *
     * @param string $prefix
     * @return void
     */
    protected function deleteRulesUnder(string $prefix): void
    {
        $criteria = Bootstrap::getObjectManager()->create(SearchCriteriaBuilder::class)
            ->addFilter(RedirectInterface::REQUEST_PATH, $prefix . '%', 'like')
            ->create();
        $repository = $this->rules();
        foreach ($repository->getList($criteria)->getItems() as $rule) {
            try {
                $repository->deleteById((int) $rule->getRedirectId());
            } catch (NoSuchEntityException) {
                // Deleted with an earlier one.
            }
        }
    }

    /**
     * The rules matching a request-path prefix, keyed by request path.
     *
     * @param string $prefix
     * @return array<string, RedirectInterface>
     */
    protected function rulesUnder(string $prefix): array
    {
        $criteria = Bootstrap::getObjectManager()->create(SearchCriteriaBuilder::class)
            ->addFilter(RedirectInterface::REQUEST_PATH, $prefix . '%', 'like')
            ->create();
        $rules = [];
        foreach ($this->rules()->getList($criteria)->getItems() as $rule) {
            $rules[$rule->getRequestPath() . '|' . $rule->getSource() . '|' . $this->storeKey($rule)] = $rule;
        }
        ksort($rules);

        return $rules;
    }

    /**
     * A rule's store views as a sorted comma list, for keys and comparisons.
     *
     * @param RedirectInterface $rule
     * @return string
     */
    protected function storeKey(RedirectInterface $rule): string
    {
        $storeIds = array_map('intval', $rule->getStoreIds());
        sort($storeIds);

        return implode(',', $storeIds);
    }

    /**
     * Empty the "Redirect Rules" cache type (compiled patterns, per-store rule flags).
     *
     * @return void
     */
    protected function cleanRuleCache(): void
    {
        Bootstrap::getObjectManager()->get(RedirectRules::class)->clean();
    }

    /**
     * @return RedirectRepositoryInterface
     */
    protected function rules(): RedirectRepositoryInterface
    {
        return Bootstrap::getObjectManager()->get(RedirectRepositoryInterface::class);
    }
}

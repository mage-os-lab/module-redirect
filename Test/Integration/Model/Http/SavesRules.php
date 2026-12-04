<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Http;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;

/**
 * Rules for the request-flow and cache tests, saved and deleted only through the repository.
 *
 * The tests run without database isolation, so a save commits and its commit events run as they
 * do for a merchant (inside the test's own transaction they never would). Every rule a test saves
 * is deleted in its tearDown(), whose change event cleans what the rule left in the rule cache.
 *
 * The "Redirect Rules" cache is cleaned before each test: a test elsewhere that saved rules inside a
 * rolled-back transaction never fired the change event that would have cleaned it.
 */
trait SavesRules
{
    /**
     * IDs of the rules this test saved.
     *
     * @var int[]|null
     */
    private ?array $savedRuleIds = [];

    /**
     * Save a rule: by default an active always-apply 301 for all store views.
     *
     * @param string $path
     * @param int $status
     * @param bool $notFoundOnly
     * @param string|null $target A path or URL; null for a 410
     * @param int[] $storeIds
     * @return RedirectInterface
     */
    private function saveRule(
        string $path,
        int $status = 301,
        bool $notFoundOnly = false,
        ?string $target = 'mageos-redirect-b3-target',
        array $storeIds = [0]
    ): RedirectInterface {
        /** @var RedirectInterface $rule */
        $rule = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        $rule->setRequestPath($path);
        $rule->setTargetType(RedirectInterface::TARGET_TYPE_URL);
        $rule->setTargetPath($target);
        $rule->setRedirectType($status);
        $rule->setNotFoundOnly($notFoundOnly);
        $rule->setIsActive(true);
        $rule->setStoreIds($storeIds);
        $rule->setSource(RedirectInterface::SOURCE_MANUAL);

        $saved                = $this->rules()->save($rule);
        $this->savedRuleIds[] = (int) $saved->getRedirectId();

        return $saved;
    }

    /**
     * Delete every rule this test saved and is still there.
     *
     * @return void
     */
    private function deleteSavedRules(): void
    {
        foreach ($this->savedRuleIds ?? [] as $redirectId) {
            try {
                $this->rules()->deleteById($redirectId);
            } catch (NoSuchEntityException) {
                // The test deleted it itself.
            }
        }
        $this->savedRuleIds = [];
    }

    /**
     * Start from an empty rule cache.
     *
     * @return void
     */
    private function cleanRuleCache(): void
    {
        Bootstrap::getObjectManager()->get(RedirectRules::class)->clean();
    }

    /**
     * The default store view's ID, resolved at run time (fixture IDs are not stable).
     *
     * @return int
     */
    private function defaultStoreId(): int
    {
        return (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getStore('default')->getId();
    }

    /**
     * @return RedirectRepositoryInterface
     */
    private function rules(): RedirectRepositoryInterface
    {
        return Bootstrap::getObjectManager()->get(RedirectRepositoryInterface::class);
    }
}

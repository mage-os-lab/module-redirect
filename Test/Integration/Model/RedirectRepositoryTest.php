<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * The repository against the database: the CRUD round trip, store links, uniqueness, partial
 * updates, the read-only fields, searchCriteria, and the by-path calls of PLAN-I §6.7 (AC-13, AC-37).
 *
 * Store views 0 (all) and the default store view exist in every installation, CI's empty one
 * included, so the tests use those two and create none.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class RedirectRepositoryTest extends TestCase
{
    /**
     * @var RedirectRepositoryInterface|null
     */
    private ?RedirectRepositoryInterface $repository = null;

    /**
     * The default store view's ID.
     *
     * @var int|null
     */
    private ?int $storeId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $objectManager    = Bootstrap::getObjectManager();
        $this->repository = $objectManager->get(RedirectRepositoryInterface::class);
        $this->storeId    = (int) $objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();
    }

    public function testASavedRuleIsReadBackWithEveryField(): void
    {
        $saved = $this->repository->save($this->rule('old-page.html', [
            'target_path'    => 'new-page.html',
            'redirect_type'  => 302,
            'not_found_only' => true,
            'is_active'      => false,
            'expires_at'     => '2099-12-31 23:00:00',
            'comment'        => 'Spring sale moved',
            'store_ids'      => [$this->storeId, 0],
        ]));
        $loaded = $this->repository->getById((int) $saved->getRedirectId());

        $this->assertSame('old-page.html', $loaded->getRequestPath());
        $this->assertSame(RedirectInterface::TARGET_TYPE_URL, $loaded->getTargetType());
        $this->assertSame('new-page.html', $loaded->getTargetPath());
        $this->assertSame(302, $loaded->getRedirectType());
        $this->assertTrue($loaded->getNotFoundOnly());
        $this->assertFalse($loaded->getIsActive());
        $this->assertSame('2099-12-31 23:00:00', $loaded->getExpiresAt());
        $this->assertSame(RedirectInterface::SOURCE_MANUAL, $loaded->getSource());
        $this->assertSame('Spring sale moved', $loaded->getComment());
        $this->assertSame([0, $this->storeId], $loaded->getStoreIds());
        $this->assertSame(0, $loaded->getHits());
        $this->assertNull($loaded->getLastHitAt());
        $this->assertNotNull($loaded->getCreatedAt());
        $this->assertNotNull($loaded->getUpdatedAt());
    }

    public function testAnEntityTargetIsStored(): void
    {
        $saved = $this->repository->save($this->rule('old-category.html', [
            'target_type'      => RedirectInterface::TARGET_TYPE_CATEGORY,
            'target_path'      => null,
            'target_entity_id' => 3,
        ]));
        $loaded = $this->repository->getById((int) $saved->getRedirectId());

        $this->assertSame(RedirectInterface::TARGET_TYPE_CATEGORY, $loaded->getTargetType());
        $this->assertSame(3, $loaded->getTargetEntityId());
        $this->assertNull($loaded->getTargetPath());
    }

    public function testARuleGivenOnlyAPathATargetAndStoreViewsTakesTheColumnDefaults(): void
    {
        $saved  = $this->repository->save($this->rule('defaults'));
        $loaded = $this->repository->getById((int) $saved->getRedirectId());

        $this->assertSame(301, $loaded->getRedirectType());
        $this->assertFalse($loaded->getNotFoundOnly());
        $this->assertTrue($loaded->getIsActive());
        $this->assertSame(RedirectInterface::SOURCE_MANUAL, $loaded->getSource());
        $this->assertSame(RedirectInterface::TARGET_TYPE_URL, $loaded->getTargetType());
        $this->assertNull($loaded->getExpiresAt());
    }

    public function testThePathIsStoredInItsNormalisedForm(): void
    {
        $normaliser = Bootstrap::getObjectManager()->get(PathNormaliser::class);
        $saved      = $this->repository->save($this->rule(' /Old-Page/?b=2&a=1 '));

        $this->assertSame(
            $normaliser->normalise(' /Old-Page/?b=2&a=1 '),
            $this->repository->getById((int) $saved->getRedirectId())->getRequestPath()
        );
    }

    public function testStoreViewsAreReplacedOnSave(): void
    {
        $saved = $this->repository->save($this->rule('moving', ['store_ids' => [0, $this->storeId]]));
        $saved->setStoreIds([$this->storeId]);
        $this->repository->save($saved);

        $this->assertSame([$this->storeId], $this->repository->getById((int) $saved->getRedirectId())->getStoreIds());
    }

    /**
     * Sent back as a fetched rule carries them, they change nothing.
     */
    public function testTheReadOnlyFieldsAreIgnoredOnSave(): void
    {
        $saved = $this->repository->save($this->rule('read-only', [
            'hits'        => 99,
            'last_hit_at' => '2001-01-01 00:00:00',
            'created_at'  => '2001-01-01 00:00:00',
            'updated_at'  => '2001-01-01 00:00:00',
        ]));
        $loaded = $this->repository->getById((int) $saved->getRedirectId());

        foreach ([$saved, $loaded] as $rule) {
            $this->assertSame(0, $rule->getHits());
            $this->assertNull($rule->getLastHitAt());
            $this->assertNotSame('2001-01-01 00:00:00', $rule->getCreatedAt());
            $this->assertNotSame('2001-01-01 00:00:00', $rule->getUpdatedAt());
        }
    }

    /**
     * What REST builds from a PUT body: an ID and the fields sent, nothing else.
     */
    public function testARuleCarryingOnlyTheFieldsToChangeChangesOnlyThose(): void
    {
        $saved = $this->repository->save($this->rule('partial', [
            'target_path' => 'kept.html',
            'comment'     => 'kept',
            'store_ids'   => [0],
        ]));
        $change = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        $change->setRedirectId($saved->getRedirectId());
        $change->setIsActive(false);
        $this->repository->save($change);

        $loaded = $this->repository->getById((int) $saved->getRedirectId());
        $this->assertFalse($loaded->getIsActive());
        $this->assertSame('partial', $loaded->getRequestPath());
        $this->assertSame('kept.html', $loaded->getTargetPath());
        $this->assertSame('kept', $loaded->getComment());
        $this->assertSame([0], $loaded->getStoreIds());
    }

    public function testExpiryCanBeClearedOnPurpose(): void
    {
        $saved  = $this->repository->save($this->rule('expiring', ['expires_at' => '2099-01-01 00:00:00']));
        $change = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        $change->setRedirectId($saved->getRedirectId());
        $change->setExpiresAt(null);
        $this->repository->save($change);

        $this->assertNull($this->repository->getById((int) $saved->getRedirectId())->getExpiresAt());
    }

    public function testSavingARuleWithAnIdNoRuleHasIsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository->save($this->rule('ghost', ['redirect_id' => 2147483000]));
    }

    public function testAnInvalidRuleIsRefusedNamingTheField(): void
    {
        $this->expectException(InputException::class);
        $this->expectExceptionMessage('"store_ids"');

        $this->repository->save($this->rule('no-stores', ['store_ids' => []]));
    }

    /**
     * @return void
     */
    public function testASecondRuleForThePathStoreViewAndSourceIsRefusedNamingTheFirst(): void
    {
        $first = $this->repository->save($this->rule('taken', ['store_ids' => [$this->storeId]]));

        try {
            $this->repository->save($this->rule('taken', ['store_ids' => [0, $this->storeId]]));
            $this->fail('The duplicate was saved.');
        } catch (InputException $e) {
            $this->assertStringContainsString('"request_path"', $e->getMessage());
            $this->assertStringContainsString('rule ' . $first->getRedirectId(), $e->getMessage());
            $this->assertStringContainsString('stores ' . $this->storeId, $e->getMessage());
        }
    }

    /**
     * Store view 0 is a value of its own: the store view's rule wins there (PLAN-I §6.4).
     */
    public function testARuleForAllStoreViewsAndOneForAStoreViewCoexist(): void
    {
        $all  = $this->repository->save($this->rule('shared', ['store_ids' => [0]]));
        $view = $this->repository->save($this->rule('shared', ['store_ids' => [$this->storeId]]));

        $this->assertNotSame($all->getRedirectId(), $view->getRedirectId());
    }

    public function testAManualAndAnAutomaticRuleForThePathCoexist(): void
    {
        $this->repository->save($this->rule('both', ['store_ids' => [$this->storeId]]));
        $auto = $this->repository->save($this->rule('both', [
            'store_ids'      => [$this->storeId],
            'source'         => RedirectInterface::SOURCE_AUTO,
            'not_found_only' => 1,
        ]));

        $this->assertNotNull($auto->getRedirectId());
    }

    public function testARuleSavedAgainIsNotItsOwnDuplicate(): void
    {
        $saved = $this->repository->save($this->rule('again'));
        $saved->setComment('edited');

        $this->assertSame('edited', $this->repository->save($saved)->getComment());
    }

    /**
     * A collection-loaded rule has no stored data, so its UPDATE writes back every field it holds;
     * updated_at must be set by the save, not left to the database
     * ([[feedback-collection-model-stored-data]]).
     */
    public function testUpdatedAtMovesWhenACollectionLoadedRuleIsSaved(): void
    {
        $saved    = $this->repository->save($this->rule('aged'));
        $resource = Bootstrap::getObjectManager()->get(RedirectResource::class);
        $resource->getConnection()->update(
            $resource->getMainTable(),
            ['updated_at' => '2001-01-01 00:00:00', 'created_at' => '2001-01-01 00:00:00'],
            ['redirect_id = ?' => $saved->getRedirectId()]
        );
        $fromCollection = Bootstrap::getObjectManager()->get(CollectionFactory::class)->create()
            ->addFieldToFilter('redirect_id', $saved->getRedirectId())
            ->getFirstItem();
        $fromCollection->setComment('touched');
        $this->repository->save($fromCollection);

        $loaded = $this->repository->getById((int) $saved->getRedirectId());
        $this->assertNotSame('2001-01-01 00:00:00', $loaded->getUpdatedAt());
        $this->assertSame('2001-01-01 00:00:00', $loaded->getCreatedAt());
    }

    public function testADeletedRuleIsGoneWithItsStoreViews(): void
    {
        $saved      = $this->repository->save($this->rule('doomed', ['store_ids' => [0, $this->storeId]]));
        $redirectId = (int) $saved->getRedirectId();

        $this->assertTrue($this->repository->deleteById($redirectId));

        $resource = Bootstrap::getObjectManager()->get(RedirectResource::class);
        $this->assertSame([], $resource->lookupStoreIds([$redirectId]));
        $this->expectException(NoSuchEntityException::class);
        $this->repository->getById($redirectId);
    }

    public function testDeletingARuleByAnIdNoRuleHasIsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository->deleteById(2147483000);
    }

    public function testGetListFiltersOnRequestPathAndSource(): void
    {
        $this->repository->save($this->rule('listed-a'));
        $auto = $this->repository->save($this->rule('listed-a', [
            'source'         => RedirectInterface::SOURCE_AUTO,
            'not_found_only' => 1,
        ]));
        $this->repository->save($this->rule('listed-b'));

        $found = $this->search([['request_path', 'listed-a', 'eq'], ['source', 'auto', 'eq']]);

        $this->assertSame([(int) $auto->getRedirectId()], $found);
    }

    /**
     * Store view IDs are exact: 0 finds the rules for all store views, not every rule.
     */
    public function testGetListFiltersOnTheStoreViewsARuleAppliesTo(): void
    {
        $all  = (int) $this->repository->save($this->rule('by-store', ['store_ids' => [0]]))->getRedirectId();
        $view = (int) $this->repository->save($this->rule('by-store', ['store_ids' => [$this->storeId]]))
            ->getRedirectId();

        $path = ['request_path', 'by-store', 'eq'];
        $this->assertSame([$view], $this->search([$path, ['store_id', $this->storeId, 'eq']]));
        $this->assertSame([$all], $this->search([$path, ['store_id', 0, 'eq']]));
        $this->assertSame([$all, $view], $this->search([$path, ['store_id', '0,' . $this->storeId, 'in']]));
    }

    public function testGetListReportsTheTotalAcrossPages(): void
    {
        foreach (['paged-1', 'paged-2', 'paged-3'] as $path) {
            $this->repository->save($this->rule($path, ['comment' => 'paged']));
        }
        $criteria = Bootstrap::getObjectManager()->get(SearchCriteriaBuilder::class)
            ->addFilter('comment', 'paged')
            ->setPageSize(2)
            ->setCurrentPage(1)
            ->create();

        $results = $this->repository->getList($criteria);

        $this->assertCount(2, $results->getItems());
        $this->assertSame(3, $results->getTotalCount());
        $this->assertSame([0, 1], array_keys($results->getItems()), 'REST lists the items, so they are a list.');
    }

    public function testSaveByPathCreatesThenUpdatesTheSameRule(): void
    {
        $created = $this->repository->saveByPath($this->rule('/by-path/', ['target_path' => 'first.html']));
        $updated = $this->repository->saveByPath($this->rule('by-path', [
            'target_path' => 'second.html',
            'store_ids'   => [0, $this->storeId],
        ]));

        $this->assertSame($created->getRedirectId(), $updated->getRedirectId());
        $loaded = $this->repository->getById((int) $created->getRedirectId());
        $this->assertSame('second.html', $loaded->getTargetPath());
        $this->assertSame([0, $this->storeId], $loaded->getStoreIds());
    }

    public function testSaveByPathRefusesStoreViewsTwoRulesCoverNamingBoth(): void
    {
        $all  = $this->repository->save($this->rule('split', ['store_ids' => [0]]));
        $view = $this->repository->save($this->rule('split', ['store_ids' => [$this->storeId]]));

        try {
            $this->repository->saveByPath($this->rule('split', ['store_ids' => [0, $this->storeId]]));
            $this->fail('The ambiguous by-path save went through.');
        } catch (InputException $e) {
            $this->assertStringContainsString(
                'rules ' . min($all->getRedirectId(), $view->getRedirectId())
                . ', ' . max($all->getRedirectId(), $view->getRedirectId()),
                $e->getMessage()
            );
        }
    }

    public function testDeleteByPathRemovesOneStoreViewThenTheRuleWithItsLast(): void
    {
        $saved      = $this->repository->save($this->rule('withdrawn', ['store_ids' => [0, $this->storeId]]));
        $redirectId = (int) $saved->getRedirectId();

        $this->repository->deleteByPath('/withdrawn/', $this->storeId);
        $this->assertSame([0], $this->repository->getById($redirectId)->getStoreIds());

        $this->repository->deleteByPath('withdrawn', 0);
        $this->expectException(NoSuchEntityException::class);
        $this->repository->getById($redirectId);
    }

    public function testDeleteByPathOnlyTouchesTheGivenSource(): void
    {
        $this->repository->save($this->rule('sourced', [
            'source'         => RedirectInterface::SOURCE_AUTO,
            'not_found_only' => 1,
        ]));

        $this->expectException(NoSuchEntityException::class);

        $this->repository->deleteByPath('sourced', $this->storeId, RedirectInterface::SOURCE_MANUAL);
    }

    public function testDeleteByPathOfAnUnknownPathIsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository->deleteByPath('never-saved', $this->storeId);
    }

    /**
     * The IDs getList() finds for AND-ed filters, ascending.
     *
     * @param array<int, array{0: string, 1: mixed, 2: string}> $filters field, value, condition
     * @return int[]
     */
    private function search(array $filters): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $builder       = $objectManager->create(SearchCriteriaBuilder::class);
        foreach ($filters as [$field, $value, $condition]) {
            $builder->addFilters([
                $objectManager->create(FilterBuilder::class)
                    ->setField($field)
                    ->setValue($value)
                    ->setConditionType($condition)
                    ->create(),
            ]);
        }
        $builder->addSortOrder(
            $objectManager->create(SortOrderBuilder::class)->setField('redirect_id')->setAscendingDirection()->create()
        );

        return array_map(
            static fn (RedirectInterface $rule): int => (int) $rule->getRedirectId(),
            $this->repository->getList($builder->create())->getItems()
        );
    }

    /**
     * A new always-apply rule from the path to /target.html in the default store view, with fields
     * replaced (by data key).
     *
     * @param string $requestPath
     * @param array<string, mixed> $fields
     * @return RedirectInterface
     */
    private function rule(string $requestPath, array $fields = []): RedirectInterface
    {
        $rule = Bootstrap::getObjectManager()->create(RedirectInterface::class);
        $rule->setRequestPath($requestPath);
        $rule->setTargetPath('target.html');
        $rule->setStoreIds([(int) $this->storeId]);
        if ($rule instanceof DataObject) {
            foreach ($fields as $key => $value) {
                $rule->setData($key, $value);
            }
        }

        return $rule;
    }
}

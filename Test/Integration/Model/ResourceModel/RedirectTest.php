<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\ResourceModel;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use MageOS\Redirect\Model\RulesChange;
use PHPUnit\Framework\TestCase;

/**
 * The resource model's part of PLAN-I §6.13 and §6.11 against the database: the change entry it
 * leaves on every saved and deleted rule, read from the database rather than from whatever loaded
 * the model, and the hit totals it reads from `mageos_redirect_hit`.
 *
 * Hit rows are written through the resource model's connection, as the hit recorder writes them;
 * nothing here writes SQL by hand.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class RedirectTest extends TestCase
{
    /**
     * @var RedirectRepositoryInterface|null
     */
    private ?RedirectRepositoryInterface $repository = null;

    /**
     * @var RedirectResource|null
     */
    private ?RedirectResource $resource = null;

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
        $this->resource   = $objectManager->get(RedirectResource::class);
        $this->storeId    = (int) $objectManager->get(StoreManagerInterface::class)->getStore('default')->getId();
    }

    public function testAnInsertRecordsNoBeforeAndTheSavedStateAfter(): void
    {
        $rule = $this->repository->save($this->rule('/blog/*/', ['store_ids' => [$this->storeId, 0]]));

        $this->assertSame(
            [
                'redirect_id' => (int) $rule->getRedirectId(),
                'before'      => null,
                'after'       => $this->expectedState('/blog/*/', [0, $this->storeId], false, true),
            ],
            $this->entry($rule)
        );
    }

    public function testAnUpdateRecordsTheStoredStateBeforeAndTheSavedStateAfter(): void
    {
        $saved = $this->repository->save($this->rule('before-path'));
        $rule  = $this->repository->getById((int) $saved->getRedirectId());
        $rule->setRequestPath('after-path');
        $rule->setStoreIds([0]);
        $rule->setNotFoundOnly(true);
        $rule->setIsActive(false);
        $this->repository->save($rule);

        $this->assertSame(
            [
                'redirect_id' => (int) $saved->getRedirectId(),
                'before'      => $this->expectedState('before-path', [$this->storeId], false, true),
                'after'       => $this->expectedState('after-path', [0], true, false),
            ],
            $this->entry($rule)
        );
    }

    /**
     * A collection-loaded rule's original data can't be trusted, and the row may have changed since
     * any model was loaded: `before` comes from the database at save time.
     */
    public function testBeforeIsReadFromTheDatabaseNotFromTheModel(): void
    {
        $saved = $this->repository->save($this->rule('stale'));
        $rule  = $this->collectionItem((int) $saved->getRedirectId());
        $this->resource->getConnection()->update(
            $this->resource->getMainTable(),
            ['is_active' => 0],
            ['redirect_id = ?' => $saved->getRedirectId()]
        );
        $rule->setComment('saved over a changed row');
        $this->repository->save($rule);

        $entry = $this->entry($rule);
        $this->assertIsArray($entry['before']);
        $this->assertFalse($entry['before']['is_active']);
    }

    public function testADeleteRecordsTheStoredStateAndNoAfter(): void
    {
        $saved      = $this->repository->save($this->rule('deleted-path', ['not_found_only' => true]));
        $redirectId = (int) $saved->getRedirectId();
        $rule       = $this->repository->getById($redirectId);
        $this->repository->delete($rule);

        $this->assertSame(
            [
                'redirect_id' => $redirectId,
                'before'      => $this->expectedState('deleted-path', [$this->storeId], true, true),
                'after'       => null,
            ],
            $this->entry($rule)
        );
    }

    /**
     * What an admin mass action or another module may do: an ID and the fields to change, saved
     * past the repository. The other fields keep their stored values, and the entry says so.
     */
    public function testAModelCarryingOnlySomeFieldsChangesOnlyThose(): void
    {
        $saved = $this->repository->save($this->rule('kept-path', ['target_path' => 'kept.html']));
        $rule  = Bootstrap::getObjectManager()->create(Redirect::class);
        $rule->setRedirectId($saved->getRedirectId());
        $rule->setIsActive(false);
        $this->resource->save($rule);

        $loaded = $this->repository->getById((int) $saved->getRedirectId());
        $this->assertSame('kept-path', $loaded->getRequestPath());
        $this->assertSame('kept.html', $loaded->getTargetPath());
        $this->assertSame([$this->storeId], $loaded->getStoreIds());
        $this->assertFalse($loaded->getIsActive());
        $this->assertSame(
            $this->expectedState('kept-path', [$this->storeId], false, false),
            $this->entry($rule)['after']
        );
    }

    public function testSavingAnIdNoRuleHasIsNoSuchEntity(): void
    {
        $rule = Bootstrap::getObjectManager()->create(Redirect::class);
        $rule->setRedirectId(2147483000);
        $rule->setRequestPath('ghost');

        $this->expectException(NoSuchEntityException::class);

        $this->resource->save($rule);
    }

    /**
     * AC-39 reads the totals over REST GET by ID, so a load by ID must carry them, not only the grid.
     */
    public function testHitTotalsAreReadOnALoadByIdAndThroughTheCollection(): void
    {
        $served = $this->repository->save($this->rule('served', ['store_ids' => [0]]));
        $this->repository->save($this->rule('never-served'));
        $this->recordHits((int) $served->getRedirectId(), [
            $this->storeId => [3, '2026-11-01 10:00:00'],
            0              => [2, '2026-11-02 08:30:00'],
        ]);

        $byId         = $this->repository->getById((int) $served->getRedirectId());
        $fromList     = $this->collectionItem((int) $served->getRedirectId());
        $neverServed  = Bootstrap::getObjectManager()->get(CollectionFactory::class)->create()
            ->addFieldToFilter('request_path', 'never-served')
            ->getFirstItem();

        foreach ([$byId, $fromList] as $rule) {
            $this->assertInstanceOf(RedirectInterface::class, $rule);
            $this->assertSame(5, $rule->getHits());
            $this->assertSame('2026-11-02 08:30:00', $rule->getLastHitAt());
        }
        $this->assertInstanceOf(RedirectInterface::class, $neverServed);
        $this->assertSame(0, $neverServed->getHits());
        $this->assertNull($neverServed->getLastHitAt());
    }

    /**
     * The totals live outside the rule row and are never written by a rule save.
     */
    public function testSavingARuleLeavesItsHitsAlone(): void
    {
        $saved = $this->repository->save($this->rule('counted'));
        $this->recordHits((int) $saved->getRedirectId(), [$this->storeId => [7, '2026-11-03 09:00:00']]);

        $rule = $this->repository->getById((int) $saved->getRedirectId());
        $rule->setHits(0);
        $rule->setComment('edited');
        $result = $this->repository->save($rule);

        $this->assertSame(7, $result->getHits());
        $this->assertSame(7, $this->repository->getById((int) $saved->getRedirectId())->getHits());
    }

    /**
     * The change entry the resource model left on a rule.
     *
     * @param RedirectInterface $rule
     * @return array<string, mixed>
     */
    private function entry(RedirectInterface $rule): array
    {
        $this->assertInstanceOf(DataObject::class, $rule);
        $entry = $rule->getData(RulesChange::MODEL_DATA_KEY);
        $this->assertIsArray($entry);

        return $entry;
    }

    /**
     * A rule state in the change event's shape, its path as stored.
     *
     * @param string $requestPath As entered
     * @param int[] $storeIds
     * @param bool $notFoundOnly
     * @param bool $isActive
     * @return array<string, mixed>
     */
    private function expectedState(string $requestPath, array $storeIds, bool $notFoundOnly, bool $isActive): array
    {
        $normaliser = Bootstrap::getObjectManager()->get(PathNormaliser::class);
        $stored     = $normaliser->normalise($requestPath);

        return [
            'request_path'   => $stored,
            'store_ids'      => $storeIds,
            'is_wildcard'    => $normaliser->isWildcard($stored),
            'literal_prefix' => $normaliser->literalPrefix($stored),
            'not_found_only' => $notFoundOnly,
            'is_active'      => $isActive,
        ];
    }

    /**
     * Write hit rows as the hit recorder does, through the resource model's connection.
     *
     * @param int $redirectId
     * @param array<int, array{0: int, 1: string}> $byStore store view ID => [hits, last hit, UTC]
     * @return void
     */
    private function recordHits(int $redirectId, array $byStore): void
    {
        $rows = [];
        foreach ($byStore as $storeId => [$hits, $lastHitAt]) {
            $rows[] = [
                'redirect_id' => $redirectId,
                'store_id'    => $storeId,
                'hits'        => $hits,
                'last_hit_at' => $lastHitAt,
            ];
        }
        $this->resource->getConnection()->insertMultiple($this->resource->getTable(RedirectResource::HIT_TABLE), $rows);
    }

    /**
     * A rule as the collection loads it: no stored data.
     *
     * @param int $redirectId
     * @return Redirect
     */
    private function collectionItem(int $redirectId): Redirect
    {
        $item = Bootstrap::getObjectManager()->get(CollectionFactory::class)->create()
            ->addFieldToFilter('redirect_id', $redirectId)
            ->getFirstItem();
        $this->assertInstanceOf(Redirect::class, $item);

        return $item;
    }

    /**
     * A new always-apply rule from the path to target.html in the default store view, with fields
     * replaced (by data key).
     *
     * @param string $requestPath
     * @param array<string, mixed> $fields
     * @return RedirectInterface
     */
    private function rule(string $requestPath, array $fields = []): RedirectInterface
    {
        $rule = Bootstrap::getObjectManager()->create(Redirect::class);
        $rule->setRequestPath($requestPath);
        $rule->setTargetPath('target.html');
        $rule->setStoreIds([(int) $this->storeId]);
        foreach ($fields as $key => $value) {
            $rule->setData($key, $value);
        }

        return $rule;
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Framework\Api\AttributeValueFactory;
use Magento\Framework\Api\ExtensionAttribute\JoinProcessorInterface;
use Magento\Framework\Api\ExtensionAttributesFactory;
use Magento\Framework\Api\SearchCriteria\CollectionProcessorInterface;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Exception\CouldNotDeleteException;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectSearchResultsInterfaceFactory;
use MageOS\Redirect\Model\Redirect;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Validator;
use MageOS\Redirect\Model\RedirectFactory;
use MageOS\Redirect\Model\RedirectRepository;
use MageOS\Redirect\Model\RedirectSearchResults;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Model\ResourceModel\Redirect\Collection;
use MageOS\Redirect\Model\ResourceModel\Redirect\CollectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The repository's decisions: what reaches the validator and the database, which exceptions a
 * caller sees, how a partial rule is applied onto the stored one, and the by-path semantics of
 * PLAN-I §6.7. The round trips against a real database are
 * Test/Integration/Model/RedirectRepositoryTest.
 *
 * The model, collection and search-results factories are Magento's generated classes, so this test
 * needs an installation to have generated them. The mutation-testing run works from the module
 * directory alone and excludes this group; the unit job, which runs inside an installation, does
 * not.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class RedirectRepositoryTest extends TestCase
{
    /**
     * The rows the doubled resource model holds, by rule ID.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $rows = [];

    /**
     * What the doubled resource model's lookup by path answers: rule ID => store view IDs.
     *
     * @var array<int, int[]>
     */
    private array $pathMatches = [];

    /**
     * The arguments the lookup by path was last called with.
     *
     * @var mixed[]|null
     */
    private ?array $pathLookup = null;

    protected function setUp(): void
    {
        $this->rows        = [];
        $this->pathMatches = [];
        $this->pathLookup  = null;
    }

    public function testAnotherImplementationOfTheInterfaceCannotBeSaved(): void
    {
        $this->expectException(CouldNotSaveException::class);

        $this->repository($this->resourceStub())->save($this->createStub(RedirectInterface::class));
    }

    public function testANewRuleIsValidatedThenSaved(): void
    {
        $rule      = $this->rule(['request_path' => 'old']);
        $validator = $this->createMock(Validator::class);
        $validator->expects($this->once())->method('validate')->with($rule);
        $resource = $this->resourceMock();
        $resource->expects($this->once())->method('save')->with($rule);

        $this->assertSame($rule, $this->repository($resource, $validator)->save($rule));
    }

    public function testARuleTheValidatorRefusesNeverReachesTheDatabase(): void
    {
        $refusal   = new InputException(__('"request_path" is required.'));
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willThrowException($refusal);
        $resource = $this->resourceMock();
        $resource->expects($this->never())->method('save');

        try {
            $this->repository($resource, $validator)->save($this->rule());
            $this->fail('The invalid rule was saved.');
        } catch (InputException $e) {
            $this->assertSame($refusal, $e);
        }
    }

    /**
     * A duplicate (InputException) or a rule deleted meanwhile (NoSuchEntityException) is the
     * caller's to act on; wrapped as CouldNotSave, a client couldn't tell which.
     */
    public function testADuplicateOrAVanishedRuleKeepsItsOwnException(): void
    {
        foreach ([new InputException(__('duplicate')), new NoSuchEntityException(__('gone'))] as $failure) {
            $resource = $this->resourceStub();
            $resource->method('save')->willThrowException($failure);

            try {
                $this->repository($resource)->save($this->rule());
                $this->fail('The failed save was not reported.');
            } catch (\Exception $e) {
                $this->assertSame($failure, $e);
            }
        }
    }

    /**
     * REST returns the message to its client, so a database's error text stays out of it: it is
     * logged, and kept as the previous exception.
     */
    public function testADatabaseFailureIsCouldNotSaveWithAGenericMessageAndTheCauseKeptAndLogged(): void
    {
        $failure  = new \RuntimeException('Deadlock found on `mageos_redirect`');
        $resource = $this->resourceStub();
        $resource->method('save')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Deadlock found'),
            ['exception' => $failure]
        );

        try {
            $this->repository($resource, null, null, null, $logger)->save($this->rule());
            $this->fail('The failed save was not reported.');
        } catch (CouldNotSaveException $e) {
            $this->assertSame($failure, $e->getPrevious());
            $this->assertSame('Could not save the redirect rule.', $e->getMessage());
        }
    }

    /**
     * Switching an expired rule off is the one save the past-date check lets through (§6.11), and the
     * validator can only know it is that save from the stored rule, so the repository reads it: only
     * when the rule is being saved inactive and holds an expiry, so no other save pays for the read.
     */
    public function testASaveThatSwitchesARuleWithAnExpiryOffGivesTheValidatorTheStoredRule(): void
    {
        $this->rows = [5 => $this->storedRow(5, ['is_active' => '1', 'expires_at' => '2020-01-01 00:00:00'])];
        $loaded     = $this->rule(['redirect_id' => 5, 'is_active' => 0, 'expires_at' => '2020-01-01 00:00:00']);
        $validator  = $this->createMock(Validator::class);
        $validator->expects($this->once())->method('validate')->with(
            $this->identicalTo($loaded),
            $this->callback(static fn (?RedirectInterface $stored): bool => $stored !== null
                && $stored->getRedirectId() === 5
                && $stored->getIsActive())
        );
        $loaded->setOrigData();

        $this->repository($this->resourceStub(), $validator)->save($loaded);
    }

    /**
     * @dataProvider savesNeedingNoStoredRule
     * @param array<string, mixed> $fields
     */
    #[DataProvider('savesNeedingNoStoredRule')]
    public function testAnyOtherSaveGivesTheValidatorNoStoredRule(array $fields): void
    {
        $this->rows = [5 => $this->storedRow(5)];
        $rule       = $this->rule($fields);
        $rule->setOrigData();
        $validator = $this->createMock(Validator::class);
        $validator->expects($this->once())->method('validate')->with($this->identicalTo($rule), null);

        $this->repository($this->resourceStub(), $validator)->save($rule);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function savesNeedingNoStoredRule(): array
    {
        return [
            'a new rule, inactive, with an expiry' => [['is_active' => 0, 'expires_at' => '2020-01-01 00:00:00']],
            'an existing rule left active'          => [['redirect_id' => 5, 'is_active' => 1,
                'expires_at' => '2020-01-01 00:00:00']],
            'an existing rule without an expiry'    => [['redirect_id' => 5, 'is_active' => 0, 'expires_at' => null]],
        ];
    }

    /**
     * What REST builds from a PUT body: a fresh rule with an ID and only the fields sent.
     */
    public function testARuleWithAnIdThatWasNeverLoadedIsAppliedOntoTheStoredRule(): void
    {
        $this->rows = [5 => $this->storedRow(5, ['target_path' => 'kept', 'is_active' => '1'])];
        $sent       = $this->rule(['redirect_id' => 5, 'is_active' => 0]);
        $resource   = $this->resourceMock();
        $resource->expects($this->once())->method('save')->with($this->callback(
            static fn (Redirect $rule): bool => $rule !== $sent && $rule->getRedirectId() === 5
        ));

        $result = $this->repository($resource)->save($sent);

        $this->assertNotSame($sent, $result);
        $this->assertSame('kept', $result->getTargetPath());
        $this->assertFalse($result->getIsActive());
        $this->assertSame([1], $result->getStoreIds());
    }

    public function testARuleWithAnIdNoRuleHasIsNoSuchEntity(): void
    {
        $resource = $this->resourceMock();
        $resource->expects($this->never())->method('save');

        $this->expectException(NoSuchEntityException::class);

        $this->repository($resource)->save($this->rule(['redirect_id' => 404]));
    }

    public function testALoadedRuleIsSavedAsItIs(): void
    {
        $rule = $this->rule($this->storedRow(5));
        $rule->setOrigData();
        $resource = $this->resourceMock();
        $resource->expects($this->never())->method('load');
        $resource->expects($this->once())->method('save')->with($rule);

        $this->assertSame($rule, $this->repository($resource)->save($rule));
    }

    public function testGetByIdReturnsTheLoadedRule(): void
    {
        $this->rows = [3 => $this->storedRow(3, ['request_path' => 'from'])];

        $this->assertSame('from', $this->repository($this->resourceStub())->getById(3)->getRequestPath());
    }

    public function testGetByIdOfAMissingRuleIsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository($this->resourceStub())->getById(99);
    }

    public function testGetListProcessesTheCriteriaAndReportsTheItemsAsAList(): void
    {
        $first      = $this->rule(['redirect_id' => 4]);
        $second     = $this->rule(['redirect_id' => 9]);
        $collection = $this->createStub(Collection::class);
        $collection->method('getItems')->willReturn([4 => $first, 9 => $second]);
        $collection->method('getSize')->willReturn(12);
        $criteria  = $this->createStub(SearchCriteriaInterface::class);
        $processor = $this->createMock(CollectionProcessorInterface::class);
        $processor->expects($this->once())->method('process')->with($criteria, $collection);

        $results = $this->repository($this->resourceStub(), null, $collection, $processor)->getList($criteria);

        $this->assertSame([$first, $second], $results->getItems());
        $this->assertSame(12, $results->getTotalCount());
        $this->assertSame($criteria, $results->getSearchCriteria());
    }

    public function testAnotherImplementationOfTheInterfaceCannotBeDeleted(): void
    {
        $this->expectException(CouldNotDeleteException::class);

        $this->repository($this->resourceStub())->delete($this->createStub(RedirectInterface::class));
    }

    public function testADeleteTheDatabaseRefusesIsCouldNotDeleteWithTheCauseKept(): void
    {
        $failure  = new \RuntimeException('Lock wait timeout');
        $resource = $this->resourceStub();
        $resource->method('delete')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('Lock wait timeout'),
            ['exception' => $failure]
        );

        try {
            $this->repository($resource, null, null, null, $logger)->delete($this->rule(['redirect_id' => 1]));
            $this->fail('The failed delete was not reported.');
        } catch (CouldNotDeleteException $e) {
            $this->assertSame($failure, $e->getPrevious());
            $this->assertSame('Could not delete the redirect rule.', $e->getMessage());
        }
    }

    public function testDeleteByIdDeletesTheStoredRule(): void
    {
        $this->rows = [6 => $this->storedRow(6)];
        $resource   = $this->resourceMock();
        $resource->expects($this->once())->method('delete')->with(
            $this->callback(static fn (Redirect $rule): bool => $rule->getRedirectId() === 6)
        );

        $this->assertTrue($this->repository($resource)->deleteById(6));
    }

    public function testSaveByPathLooksUpTheStoredFormOfThePath(): void
    {
        $this->repository($this->resourceStub())->saveByPath($this->rule([
            'request_path' => '/old-page.html/',
            'source'       => 'auto',
            'store_ids'    => [2, 1],
        ]));

        $this->assertSame(['old-page.html', 'auto', [2, 1]], $this->pathLookup);
    }

    public function testSaveByPathCreatesARuleWhenNoneHasThePathAndIgnoresTheGivenId(): void
    {
        $rule     = $this->rule(['redirect_id' => 77, 'request_path' => 'old']);
        $resource = $this->resourceMock();
        $resource->expects($this->never())->method('load');
        $resource->expects($this->once())->method('save')->with($rule);

        $saved = $this->repository($resource)->saveByPath($rule);

        $this->assertSame($rule, $saved);
        $this->assertNull($saved->getRedirectId());
    }

    public function testSaveByPathUpdatesTheOneRuleThatHasThePathReplacingItsStoreViews(): void
    {
        $this->rows        = [8 => $this->storedRow(8, ['comment' => 'kept', 'store_ids' => [1]])];
        $this->pathMatches = [8 => [1]];
        $sent              = $this->rule([
            'redirect_id'  => 77,
            'request_path' => 'old',
            'target_path'  => 'newer',
            'store_ids'    => [1, 2],
        ]);
        $resource = $this->resourceMock();
        $resource->expects($this->once())->method('save')->with($this->callback(
            static fn (Redirect $rule): bool => $rule->getRedirectId() === 8
                && $rule->getTargetPath() === 'newer'
                && $rule->getComment() === 'kept'
                && $rule->getStoreIds() === [1, 2]
        ));

        $this->assertSame(8, $this->repository($resource)->saveByPath($sent)->getRedirectId());
    }

    public function testSaveByPathRefusesStoreViewsThatTwoRulesShareNamingBoth(): void
    {
        $this->pathMatches = [3 => [1], 11 => [2]];
        $resource          = $this->resourceMock();
        $resource->expects($this->never())->method('save');

        $this->expectException(InputException::class);
        $this->expectExceptionMessageMatches('/rules 3, 11\b/');

        $this->repository($resource)->saveByPath($this->rule(['request_path' => 'old', 'store_ids' => [1, 2]]));
    }

    public function testDeleteByPathOfAPathNoRuleHasIsNoSuchEntity(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $this->repository($this->resourceStub())->deleteByPath('nowhere', 1);
    }

    public function testDeleteByPathLooksUpTheStoredFormOfThePathInThatStoreView(): void
    {
        $this->rows        = [2 => $this->storedRow(2, ['store_ids' => [3]])];
        $this->pathMatches = [2 => [3]];

        $this->repository($this->resourceStub())->deleteByPath('/old/', 3, 'auto');

        $this->assertSame(['old', 'auto', [3]], $this->pathLookup);
    }

    public function testDeleteByPathDeletesTheRuleWithItsLastStoreView(): void
    {
        $this->rows        = [2 => $this->storedRow(2, ['store_ids' => [3]])];
        $this->pathMatches = [2 => [3]];
        $resource          = $this->resourceMock();
        $resource->expects($this->once())->method('delete');
        $resource->expects($this->never())->method('save');

        $this->assertTrue($this->repository($resource)->deleteByPath('old', 3));
    }

    /**
     * Past the validator: a rule whose expiry has passed must still lose a store view.
     */
    public function testDeleteByPathRemovesOneStoreViewFromARuleWithMoreWithoutValidating(): void
    {
        $this->rows        = [2 => $this->storedRow(2, ['store_ids' => [1, 3], 'expires_at' => '2001-01-01 00:00:00'])];
        $this->pathMatches = [2 => [3]];
        $validator         = $this->createMock(Validator::class);
        $validator->expects($this->never())->method('validate');
        $resource = $this->resourceMock();
        $resource->expects($this->never())->method('delete');
        $resource->expects($this->once())->method('save')->with($this->callback(
            static fn (Redirect $rule): bool => $rule->getStoreIds() === [1]
        ));

        $this->assertTrue($this->repository($resource, $validator)->deleteByPath('old', 3));
    }

    public function testAStoreViewThatCannotBeRemovedIsCouldNotDeleteWithTheCauseKept(): void
    {
        $this->rows        = [2 => $this->storedRow(2, ['store_ids' => [1, 3]])];
        $this->pathMatches = [2 => [3]];
        $failure           = new \RuntimeException('Lock wait timeout');
        $resource          = $this->resourceStub();
        $resource->method('save')->willThrowException($failure);

        try {
            $this->repository($resource)->deleteByPath('old', 3);
            $this->fail('The failed removal was not reported.');
        } catch (CouldNotDeleteException $e) {
            $this->assertSame($failure, $e->getPrevious());
            $this->assertStringNotContainsString('Lock wait timeout', $e->getMessage());
        }
    }

    /**
     * A resource model double over $this->rows and $this->pathMatches, for a test that sets no
     * expectations on it.
     *
     * @return RedirectResource&Stub
     */
    private function resourceStub(): RedirectResource
    {
        $resource = $this->createStub(RedirectResource::class);
        $this->program($resource);

        return $resource;
    }

    /**
     * The same double, for a test that sets expectations on it.
     *
     * @return RedirectResource&MockObject
     */
    private function resourceMock(): RedirectResource
    {
        $resource = $this->createMock(RedirectResource::class);
        $this->program($resource);

        return $resource;
    }

    /**
     * Make a resource model double load from $this->rows and look paths up in $this->pathMatches.
     *
     * @param RedirectResource&Stub $resource
     * @return void
     */
    private function program(RedirectResource $resource): void
    {
        $resource->method('getIdFieldName')->willReturn('redirect_id');
        $resource->method('load')->willReturnCallback(
            function (Redirect $rule, int $redirectId) use ($resource): RedirectResource {
                $rows = $this->rows;
                if (isset($rows[$redirectId])) {
                    $rule->setData($rows[$redirectId]);
                    $rule->setOrigData();
                }

                return $resource;
            }
        );
        $resource->method('findRedirectIdsByPath')->willReturnCallback(
            function (string $path, string $source, array $storeIds): array {
                $this->pathLookup = [$path, $source, $storeIds];

                return $this->pathMatches;
            }
        );
    }

    /**
     * The repository over doubles; a validator that passes everything unless one is given.
     *
     * @param RedirectResource $resource
     * @param Validator|null $validator
     * @param Collection|null $collection
     * @param CollectionProcessorInterface|null $processor
     * @param LoggerInterface|null $logger
     * @return RedirectRepository
     */
    private function repository(
        RedirectResource $resource,
        ?Validator $validator = null,
        ?Collection $collection = null,
        ?CollectionProcessorInterface $processor = null,
        ?LoggerInterface $logger = null
    ): RedirectRepository {
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturnCallback(fn (): Redirect => $this->rule([], $resource));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection ?? $this->createStub(Collection::class));
        $resultsFactory = $this->createStub(RedirectSearchResultsInterfaceFactory::class);
        $resultsFactory->method('create')->willReturn(new RedirectSearchResults());

        return new RedirectRepository(
            $redirectFactory,
            $resource,
            $collectionFactory,
            $resultsFactory,
            $processor ?? $this->createStub(CollectionProcessorInterface::class),
            $this->createStub(JoinProcessorInterface::class),
            $validator ?? $this->createStub(Validator::class),
            new PathNormaliser(),
            $logger ?? $this->createStub(LoggerInterface::class)
        );
    }

    /**
     * A stored rule's row as a load leaves it, with fields replaced.
     *
     * @param int $redirectId
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function storedRow(int $redirectId, array $fields = []): array
    {
        return array_merge([
            'redirect_id'    => (string) $redirectId,
            'request_path'   => 'old',
            'target_type'    => 'url',
            'target_path'    => 'new',
            'redirect_type'  => '301',
            'not_found_only' => '0',
            'is_active'      => '1',
            'source'         => 'manual',
            'store_ids'      => [1],
        ], $fields);
    }

    /**
     * A rule model over the given data.
     *
     * @param array<string, mixed> $data
     * @param RedirectResource|null $resource
     * @return Redirect
     */
    private function rule(array $data = [], ?RedirectResource $resource = null): Redirect
    {
        if ($resource === null) {
            $resource = $this->createStub(RedirectResource::class);
            $resource->method('getIdFieldName')->willReturn('redirect_id');
        }

        return new Redirect(
            $this->createStub(Context::class),
            $this->createStub(Registry::class),
            $this->createStub(ExtensionAttributesFactory::class),
            $this->createStub(AttributeValueFactory::class),
            $resource,
            null,
            $data
        );
    }
}

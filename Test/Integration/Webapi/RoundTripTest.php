<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Webapi;

use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use PHPUnit\Framework\TestCase;

/**
 * A rule as REST sends it out and takes it back (AC-13): every field a scalar or a list of store
 * view IDs, and a fetched rule accepted back unchanged — read-only fields included, which a field
 * without a setter would make REST refuse — with those fields ignored.
 *
 * Exercises Magento's own output and input processors on this module's Data interface, which is
 * the part under test; it does not go through HTTP.
 *
 * @magentoAppArea webapi_rest
 * @magentoDbIsolation enabled
 */
class RoundTripTest extends TestCase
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

    public function testEveryFieldGoesOutAsAScalarOrAListOfStoreViewIds(): void
    {
        $output = $this->fetched($this->servedRule());

        $this->assertSame(
            [
                'comment', 'created_at', 'expires_at', 'hits', 'is_active', 'last_hit_at', 'not_found_only',
                'redirect_id', 'redirect_type', 'request_path', 'sort_order', 'source', 'store_ids', 'target_path',
                'target_type', 'updated_at',
            ],
            $this->sortedKeys($output)
        );
        foreach ($output as $field => $value) {
            if ($field === 'store_ids') {
                $this->assertSame([0, $this->storeId], $value);
                continue;
            }
            $this->assertIsScalar($value, $field);
        }
        $this->assertSame(4, $output['hits']);
        $this->assertSame('2026-11-01 10:00:00', $output['last_hit_at']);
        $this->assertTrue($output['not_found_only']);
        $this->assertSame(307, $output['redirect_type']);
    }

    public function testAFetchedRuleIsAcceptedBackAndItsReadOnlyFieldsAreIgnored(): void
    {
        $rule   = $this->servedRule();
        $output = $this->fetched($rule);
        $output['comment']     = 'edited over REST';
        $output['hits']        = 1000;
        $output['last_hit_at'] = '2001-01-01 00:00:00';
        $output['created_at']  = '2001-01-01 00:00:00';

        /** @var RedirectInterface[] $input */
        $input = Bootstrap::getObjectManager()->get(ServiceInputProcessor::class)
            ->process(RedirectRepositoryInterface::class, 'save', ['redirect' => $output]);
        $this->repository->save($input[0]);

        $loaded = $this->repository->getById((int) $rule->getRedirectId());
        $this->assertSame('edited over REST', $loaded->getComment());
        $this->assertSame(4, $loaded->getHits());
        $this->assertSame('2026-11-01 10:00:00', $loaded->getLastHitAt());
        $this->assertSame($rule->getCreatedAt(), $loaded->getCreatedAt());
        $this->assertSame([0, $this->storeId], $loaded->getStoreIds());
        $this->assertSame('2099-06-30 12:00:00', $loaded->getExpiresAt());
    }

    /**
     * A not-found-only 307 in store views 0 and the default one, expiring in 2099, served 4 times.
     *
     * @return RedirectInterface
     */
    private function servedRule(): RedirectInterface
    {
        $objectManager = Bootstrap::getObjectManager();
        $rule          = $objectManager->create(RedirectInterface::class);
        $rule->setRequestPath('round-trip');
        $rule->setTargetPath('https://example.com/landing?from=old');
        $rule->setRedirectType(307);
        $rule->setNotFoundOnly(true);
        $rule->setExpiresAt('2099-06-30 12:00:00');
        $rule->setComment('fetched and sent back');
        $rule->setStoreIds([0, (int) $this->storeId]);
        $saved = $this->repository->save($rule);

        $resource = $objectManager->get(RedirectResource::class);
        $resource->getConnection()->insert($resource->getTable(RedirectResource::HIT_TABLE), [
            'redirect_id' => $saved->getRedirectId(),
            'store_id'    => $this->storeId,
            'hits'        => 4,
            'last_hit_at' => '2026-11-01 10:00:00',
        ]);

        return $this->repository->getById((int) $saved->getRedirectId());
    }

    /**
     * The rule as GET /V1/mageos-redirect/redirects/:redirectId answers it.
     *
     * @param RedirectInterface $rule
     * @return array<string, mixed>
     */
    private function fetched(RedirectInterface $rule): array
    {
        $output = Bootstrap::getObjectManager()->get(ServiceOutputProcessor::class)
            ->process($rule, RedirectRepositoryInterface::class, 'getById');
        $this->assertIsArray($output);

        return $output;
    }

    /**
     * An array's keys, sorted.
     *
     * @param array<string, mixed> $array
     * @return string[]
     */
    private function sortedKeys(array $array): array
    {
        $keys = array_keys($array);
        sort($keys);

        return $keys;
    }
}

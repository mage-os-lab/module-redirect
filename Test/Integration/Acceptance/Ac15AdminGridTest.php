<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Model\ResourceModel\Redirect as RedirectResource;
use MageOS\Redirect\Test\Integration\Fixture\AdminTestCase;
use MageOS\Redirect\Test\Integration\Fixture\CrossesRequestBoundaries;

/**
 * PLAN-I §7 AC-15: the grid lists and filters (expiry, hits, last hit included); AC-39: the grid
 * sorts by hits.
 *
 * Read as the grid reads it, through mui/index/render (as MageOS_Faq's GridSearchTest and core's
 * CMS grid tests do). Every request filters on this test's path prefix, so only its rules are
 * listed. Hits are recorded through Api\HitRecorderInterface, the one way a hit is counted.
 *
 * §6.14: namespace `mageos_redirect_listing`; filter keys `redirect_id` (range), `request_path`,
 * `target_path`, `redirect_type`, `not_found_only`, `is_active`, `expired` (1/0), `store_id` (exact
 * ID; 0 = rules for all store views), `source`, `expires_at` / `last_hit_at` / `updated_at` (date
 * ranges, admin locale format, here en_US m/d/Y) and `hits` (range). Text filters are sent as
 * `filters[<key>]=value`, ranges as `filters[<key>][from|to]`.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class Ac15AdminGridTest extends AdminTestCase
{
    use CrossesRequestBoundaries;

    /**
     * @return void
     */
    public function testTheGridListsExpiryHitsAndLastHit(): void
    {
        $expiring = $this->gridRule('expiring', ['expires_at' => gmdate('Y-m-d H:i:s', (int) strtotime('+10 days'))]);
        $plain    = $this->gridRule('plain');
        $this->hit($plain, 3);

        $items = $this->grid(['filters' => ['request_path' => $this->prefix]]);

        $this->assertSame([$this->id($expiring), $this->id($plain)], $this->ids($items, true));
        $byId = array_column($items, null, 'redirect_id');
        // The value itself may be shown in the admin's time zone, so only its presence is compared.
        $this->assertNotEmpty($byId[$this->id($expiring)]['expires_at'] ?? null, 'expires_at is listed.');
        $this->assertEmpty($byId[$this->id($plain)]['expires_at'] ?? null, 'No expiry, none listed.');
        $this->assertSame(0, (int) ($byId[$this->id($expiring)]['hits'] ?? -1));
        $this->assertSame(3, (int) ($byId[$this->id($plain)]['hits'] ?? -1));
        $this->assertNotEmpty($byId[$this->id($plain)]['last_hit_at'] ?? null, 'last_hit_at is listed.');
    }

    /**
     * @return void
     */
    public function testTheGridFiltersOnRequestPath(): void
    {
        $shoes = $this->gridRule('shoes');
        $this->gridRule('boots');

        $items = $this->grid(['filters' => ['request_path' => $this->prefix . 'shoes']]);

        $this->assertSame([$this->id($shoes)], $this->ids($items, true));
    }

    /**
     * @return void
     */
    public function testTheGridFiltersOnHits(): void
    {
        $busy = $this->gridRule('busy');
        $idle = $this->gridRule('idle');
        $this->hit($busy, 5);
        $this->hit($idle, 1);

        $items = $this->grid(['filters' => ['request_path' => $this->prefix, 'hits' => ['from' => '2']]]);

        $this->assertSame([$this->id($busy)], $this->ids($items, true));
    }

    /**
     * @return void
     */
    public function testTheGridFiltersOnExpiry(): void
    {
        $soon = $this->gridRule('soon', ['expires_at' => gmdate('Y-m-d H:i:s', strtotime('+10 days'))]);
        $this->gridRule('later', ['expires_at' => gmdate('Y-m-d H:i:s', strtotime('+40 days'))]);
        $this->gridRule('never');

        $items = $this->grid(['filters' => [
            'request_path' => $this->prefix,
            'expires_at'   => [
                'from' => date('m/d/Y', (int) strtotime('+5 days')),
                'to'   => date('m/d/Y', (int) strtotime('+20 days')),
            ],
        ]]);

        $this->assertSame([$this->id($soon)], $this->ids($items, true));
    }

    /**
     * §6.14: `expired` = 1 lists the rules the expiry job deactivated (an expiry date that has
     * passed), `expired` = 0 the others.
     *
     * An expired rule can't be saved through the validator (every past date is refused), so the
     * date is moved into the past through the rule's resource model, as Ac38ExpiryTest does.
     *
     * @return void
     */
    public function testTheGridFiltersOnExpiredYes(): void
    {
        [, $expired] = $this->liveAndExpiredRules();

        $yes = $this->grid(['filters' => ['request_path' => $this->prefix, 'expired' => '1']]);

        $this->assertSame([$this->id($expired)], $this->ids($yes, true));
    }

    /**
     * `expired` = 0 lists the rules whose expiry has not passed (see the test above).
     *
     * @return void
     */
    public function testTheGridFiltersOnExpiredNo(): void
    {
        [$live] = $this->liveAndExpiredRules();

        $no = $this->grid(['filters' => ['request_path' => $this->prefix, 'expired' => '0']]);

        $this->assertSame([$this->id($live)], $this->ids($no, true));
    }

    /**
     * One rule with an expiry in the future, one the expiry job deactivated.
     *
     * @return RedirectInterface[] [live, expired]
     */
    private function liveAndExpiredRules(): array
    {
        $live    = $this->gridRule('live', ['expires_at' => gmdate('Y-m-d H:i:s', (int) strtotime('+10 days'))]);
        $expired = $this->gridRule('expired', ['expires_at' => gmdate('Y-m-d H:i:s', (int) strtotime('+10 days'))]);
        $model   = $this->rules()->getById($this->id($expired));
        $model->setExpiresAt(gmdate('Y-m-d H:i:s', (int) strtotime('-2 days')));
        $model->setIsActive(false);
        $this->_objectManager->get(RedirectResource::class)->save($model);

        return [$live, $expired];
    }

    /**
     * §6.14: `store_id` is an exact ID, and 0 lists the rules for all store views.
     *
     * @return void
     */
    public function testTheGridFiltersOnStoreIdZeroForAllStoreViews(): void
    {
        $storeId    = (int) $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
        $everywhere = $this->gridRule('everywhere');
        $this->gridRule('one', ['store_ids' => [$storeId]]);

        $all = $this->grid(['filters' => ['request_path' => $this->prefix, 'store_id' => '0']]);

        $this->assertSame([$this->id($everywhere)], $this->ids($all, true));
    }

    /**
     * @return void
     */
    public function testTheGridFiltersOnAStoreViewId(): void
    {
        $storeId = (int) $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
        $this->gridRule('everywhere');
        $one = $this->gridRule('one', ['store_ids' => [$storeId]]);

        $view = $this->grid(['filters' => ['request_path' => $this->prefix, 'store_id' => (string) $storeId]]);

        $this->assertSame([$this->id($one)], $this->ids($view, true));
    }

    /**
     * @return void
     */
    public function testTheGridFiltersOnLastHit(): void
    {
        $served = $this->gridRule('served');
        $this->gridRule('unserved');
        $this->hit($served, 1);

        $items = $this->grid(['filters' => [
            'request_path' => $this->prefix,
            'last_hit_at'  => ['from' => date('m/d/Y', strtotime('-1 day'))],
        ]]);

        $this->assertSame([$this->id($served)], $this->ids($items, true));
    }

    /**
     * AC-39: sorted by hits, most first — how a merchant finds the rules nobody uses.
     *
     * @return void
     */
    public function testTheGridSortsByHits(): void
    {
        $few  = $this->gridRule('few');
        $none = $this->gridRule('none');
        $many = $this->gridRule('many');
        $this->hit($few, 1);
        $this->hit($many, 4);

        $descending = $this->grid([
            'filters' => ['request_path' => $this->prefix],
            'sorting' => ['field' => 'hits', 'direction' => 'desc'],
        ]);

        $this->assertSame([$this->id($many), $this->id($few), $this->id($none)], $this->ids($descending));
    }

    /**
     * @return void
     */
    public function testTheGridSortsByHitsAscending(): void
    {
        $few  = $this->gridRule('few');
        $none = $this->gridRule('none');
        $many = $this->gridRule('many');
        $this->hit($few, 1);
        $this->hit($many, 4);

        $ascending = $this->grid([
            'filters' => ['request_path' => $this->prefix],
            'sorting' => ['field' => 'hits', 'direction' => 'asc'],
        ]);

        $this->assertSame([$this->id($none), $this->id($few), $this->id($many)], $this->ids($ascending));
    }

    /**
     * Read the listing's data as the grid does.
     *
     * @param array<string, mixed> $parameters
     * @return array<int, array<string, mixed>>
     */
    private function grid(array $parameters): array
    {
        $this->getRequest()->getHeaders()->addHeaderLine('Accept', 'application/json');
        $this->dispatch('backend/mui/index/render/?' . http_build_query(
            ['namespace' => 'mageos_redirect_listing'] + $parameters
        ));
        $body = (string) $this->getResponse()->getBody();
        $data = json_decode($body, true);
        $this->assertIsArray($data, 'The listing answered JSON: ' . substr($body, 0, 500));

        return array_values((array) ($data['items'] ?? []));
    }

    /**
     * Save a rule under this test's prefix.
     *
     * @param string $name
     * @param array<string, mixed> $data
     * @return RedirectInterface
     */
    private function gridRule(string $name, array $data = []): RedirectInterface
    {
        return $this->rule($data + [
            'request_path' => $this->prefix . $name,
            'target_path'  => $this->prefix . 'new-' . $name,
        ]);
    }

    /**
     * Count served responses for a rule in the default store view.
     *
     * Each count is a response of its own: the recorder counts a rule once per response, so the
     * request ends after each one, as production does.
     *
     * @param RedirectInterface $rule
     * @param int $times
     * @return void
     */
    private function hit(RedirectInterface $rule, int $times): void
    {
        $storeId  = (int) $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
        $recorder = $this->_objectManager->get(HitRecorderInterface::class);
        for ($i = 0; $i < $times; $i++) {
            $recorder->record($this->id($rule), $storeId);
            $this->endRequest();
        }
    }

    /**
     * The rule IDs listed, in order or sorted.
     *
     * @param array<int, array<string, mixed>> $items
     * @param bool $sorted
     * @return int[]
     */
    private function ids(array $items, bool $sorted = false): array
    {
        $ids = array_map('intval', array_column($items, 'redirect_id'));
        if ($sorted) {
            sort($ids);
        }

        return $ids;
    }

    /**
     * @param RedirectInterface $rule
     * @return int
     */
    private function id(RedirectInterface $rule): int
    {
        return (int) $rule->getRedirectId();
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Test\Fixture\Store as StoreFixture;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Test\Integration\Fixture\EntityUrls;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-13, everything that doesn't need the network: CRUD round trip; store_ids required;
 * 400 with field names; searchCriteria filters on request_path and store_id; every response field
 * scalar. (L: one call with a real token is in the live script.)
 *
 * A request body goes through core's ServiceInputProcessor, as the REST controller builds the
 * service arguments from JSON (snake_case fields, the setters); the answer goes through core's
 * ServiceOutputProcessor, as the REST controller serialises it; errors through core's
 * ErrorProcessor, which picks the HTTP status. Only the HTTP transport is missing.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac13RestRoundTripTest extends TestCase
{
    use EntityUrls;
    use ManagesRules;

    /**
     * @var string|null
     */
    private ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac13-' . uniqid() . '/';
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * POST, GET, PUT (the fetched rule changed and sent back), DELETE, then GET → 404.
     *
     * @return void
     */
    public function testCreateReadUpdateDelete(): void
    {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 86400 * 30);
        $created   = $this->call('save', ['redirect' => [
            'request_path'   => $this->prefix . 'old',
            'target_type'    => 'url',
            'target_path'    => $this->prefix . 'new',
            'redirect_type'  => 302,
            'not_found_only' => false,
            'is_active'      => true,
            'store_ids'      => [0],
            'expires_at'     => $expiresAt,
            'comment'        => 'AC-13',
        ]]);
        $redirectId = (int) $created['redirect_id'];
        $this->keepRule($redirectId);

        $this->assertGreaterThan(0, $redirectId);
        $this->assertSame($this->prefix . 'old', $created['request_path']);
        $this->assertSame(302, $created['redirect_type']);
        $this->assertSame($expiresAt, $created['expires_at']);
        $this->assertSame('AC-13', $created['comment']);

        $fetched = $this->call('getById', ['redirectId' => $redirectId]);
        $this->assertSame($created['target_path'], $fetched['target_path']);

        // The fetched rule, changed and sent back whole; PUT /:redirectId puts the path's ID into the
        // body's redirect_id (F9).
        $changed                  = $fetched;
        $changed['target_path']   = $this->prefix . 'newer';
        $changed['redirect_type'] = 301;
        $changed['redirect_id']   = $redirectId;
        $updated                  = $this->call('save', ['redirect' => $changed]);
        $this->assertSame($redirectId, (int) $updated['redirect_id']);
        $this->assertSame($this->prefix . 'newer', $updated['target_path']);
        $this->assertSame(301, $updated['redirect_type']);

        $this->assertTrue($this->call('deleteById', ['redirectId' => $redirectId]));
        $this->assertSame(404, $this->httpStatus(fn () => $this->call('getById', ['redirectId' => $redirectId])));
    }

    /**
     * hits and last_hit_at are read-only: a body carrying them saves, and they are ignored.
     *
     * @return void
     */
    public function testReadOnlyFieldsAreIgnoredOnSave(): void
    {
        $created = $this->call('save', ['redirect' => [
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'store_ids'    => [0],
            'hits'         => 99,
            'last_hit_at'  => '2001-01-01 00:00:00',
        ]]);
        $this->keepRule((int) $created['redirect_id']);

        $this->assertSame(0, $created['hits'] ?? 0);
        $this->assertArrayNotHasKey('last_hit_at', array_filter($created, static fn ($value) => $value !== null));
    }

    /**
     * Missing store_ids: refused with an InputException naming the field, which REST sends as 400.
     *
     * @return void
     */
    public function testStoreIdsAreRequired(): void
    {
        try {
            $this->call('save', ['redirect' => [
                'request_path' => $this->prefix . 'old',
                'target_path'  => $this->prefix . 'new',
            ]]);
            $this->fail('A rule without store_ids was saved.');
        } catch (InputException $exception) {
            $this->assertStringContainsString('store_ids', $this->messages($exception));
            $masked = Bootstrap::getObjectManager()->get(ErrorProcessor::class)->maskException($exception);
            $this->assertSame(400, $masked->getHttpCode());
            $this->assertStringContainsString('store_ids', $masked->getMessage() . ' ' . $this->maskedErrors($masked));
        }
    }

    /**
     * Each invalid field is a 400 naming it.
     *
     * @return void
     */
    public function testAnInvalidFieldIsA400NamingIt(): void
    {
        $status = $this->httpStatus(fn () => $this->call('save', ['redirect' => [
            'request_path'  => $this->prefix . 'old',
            'target_path'   => $this->prefix . 'new',
            'redirect_type' => 303,
            'store_ids'     => [0],
        ]]), 'redirect_type');

        $this->assertSame(400, $status);
    }

    /**
     * searchCriteria on request_path and on store_id (the store views a rule applies to).
     *
     * Whether a store_id filter also returns all-store-views rules is not fixed by §6.7, so the rules
     * here are for single store views.
     *
     * @return void
     */
    #[DataFixture(StoreFixture::class, as: 'store_b')]
    public function testSearchCriteriaFilterOnRequestPathAndStoreId(): void
    {
        $storeA = (int) Bootstrap::getObjectManager()->get(StoreManagerInterface::class)
            ->getDefaultStoreView()->getId();
        $storeB = $this->fixtureId('store_b');
        $onA    = $this->rule(['request_path' => $this->prefix . 'a', 'target_path' => 'x', 'store_ids' => [$storeA]]);
        $onB    = $this->rule(['request_path' => $this->prefix . 'b', 'target_path' => 'x', 'store_ids' => [$storeB]]);

        $byPath = $this->list([['request_path', $this->prefix . 'a', 'eq']]);
        $this->assertSame([(int) $onA->getRedirectId()], $this->ids($byPath));

        $byStore = $this->list([['request_path', $this->prefix . '%', 'like'], ['store_id', (string) $storeB, 'eq']]);
        $this->assertSame([(int) $onB->getRedirectId()], $this->ids($byStore));
    }

    /**
     * Every field REST sends is a scalar or null; store_ids is a list of integers.
     *
     * @return void
     */
    public function testEveryResponseFieldIsScalar(): void
    {
        $rule = $this->rule([
            'request_path' => $this->prefix . 'old',
            'target_path'  => $this->prefix . 'new',
            'expires_at'   => gmdate('Y-m-d H:i:s', time() + 86400),
            'comment'      => 'scalar',
        ]);

        $one  = $this->call('getById', ['redirectId' => (int) $rule->getRedirectId()]);
        $list = $this->list([['request_path', $this->prefix . 'old', 'eq']]);

        $this->assertNotEmpty($list['items'] ?? []);
        foreach ([$one, ...($list['items'] ?? [])] as $item) {
            foreach ($item as $field => $value) {
                if ($field === 'store_ids') {
                    $this->assertIsArray($value);
                    // A loop, not assertContainsOnly('int'): that is deprecated in PHPUnit 12 and its
                    // replacement assertContainsOnlyInt() does not exist before 11.
                    foreach ($value as $storeId) {
                        $this->assertIsInt($storeId, 'store_ids holds integers');
                    }
                    continue;
                }
                if ($field === 'extension_attributes') {
                    continue;
                }
                $this->assertTrue($value === null || \is_scalar($value), \sprintf(
                    '%s is %s, not a scalar.',
                    $field,
                    get_debug_type($value)
                ));
            }
        }
    }

    /**
     * Call a repository method as REST does: arguments from a JSON-shaped array, the answer as
     * REST serialises it.
     *
     * @param string $method
     * @param array<string, mixed> $input
     * @return mixed
     */
    private function call(string $method, array $input): mixed
    {
        $objectManager = Bootstrap::getObjectManager();
        $arguments     = $objectManager->get(ServiceInputProcessor::class)
            ->process(RedirectRepositoryInterface::class, $method, $input);
        $result        = $objectManager->get(RedirectRepositoryInterface::class)->$method(...$arguments);

        return $objectManager->get(ServiceOutputProcessor::class)
            ->process($result, RedirectRepositoryInterface::class, $method);
    }

    /**
     * GET with searchCriteria filters, each [field, value, condition], one filter group each.
     *
     * @param array<int, array{0: string, 1: string, 2: string}> $filters
     * @return array<string, mixed>
     */
    private function list(array $filters): array
    {
        $builder = Bootstrap::getObjectManager()->create(SearchCriteriaBuilder::class);
        foreach ($filters as [$field, $value, $condition]) {
            $builder->addFilter($field, $value, $condition);
        }
        $result = Bootstrap::getObjectManager()->get(RedirectRepositoryInterface::class)->getList($builder->create());

        return (array) Bootstrap::getObjectManager()->get(ServiceOutputProcessor::class)
            ->process($result, RedirectRepositoryInterface::class, 'getList');
    }

    /**
     * The IDs in a serialised list, sorted.
     *
     * @param array<string, mixed> $list
     * @return int[]
     */
    private function ids(array $list): array
    {
        $ids = array_map('intval', array_column($list['items'] ?? [], 'redirect_id'));
        sort($ids);

        return $ids;
    }

    /**
     * The HTTP status REST would answer a failing call with; optionally assert a field is named.
     *
     * @param callable $call
     * @param string|null $field
     * @return int
     */
    private function httpStatus(callable $call, ?string $field = null): int
    {
        try {
            $call();
        } catch (\Exception $exception) {
            $masked = Bootstrap::getObjectManager()->get(ErrorProcessor::class)->maskException($exception);
            if ($field !== null) {
                $this->assertStringContainsString(
                    $field,
                    $masked->getMessage() . ' ' . $this->maskedErrors($masked),
                    'The 400 names the field.'
                );
            }

            return $masked->getHttpCode();
        }
        $this->fail('The call succeeded.');
    }

    /**
     * Every message of an InputException.
     *
     * @param InputException $exception
     * @return string
     */
    private function messages(InputException $exception): string
    {
        $messages = [$exception->getMessage()];
        foreach ($exception->getErrors() as $error) {
            $messages[] = $error->getMessage();
        }

        return implode(' | ', $messages);
    }

    /**
     * The per-field errors REST sends beside the message.
     *
     * @param WebapiException $exception
     * @return string
     */
    private function maskedErrors(WebapiException $exception): string
    {
        return implode(' | ', array_map(
            static fn ($error): string => $error instanceof \Throwable ? $error->getMessage() : (string) $error,
            (array) $exception->getErrors()
        ));
    }
}

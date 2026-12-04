<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §7 AC-12: validation — self-loop, duplicate, empty path, bad type, `$n` overflow, > 5 `*`,
 * bare `*` always-apply rule, missing store_ids, past expires_at — each refused with a message
 * naming the field. (U)
 *
 * Through the repository, the way admin, REST and import all arrive (§6.3: one Validator). A message
 * "names the field" when the exception's message, or one of its errors', contains the REST field
 * name. For two cases §6 doesn't say which of two fields is named, so either is accepted (listed in
 * the verifier's report): a self-loop (target_path or request_path) and a bare `*` always-apply rule
 * (request_path or not_found_only). Each refused rule is also shown not to be stored.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac12ValidationTest extends TestCase
{
    use ManagesRules;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        // No deleteRules(): a refused save rolls back a nested transaction, after which the adapter
        // refuses further transactional statements ("Rolled back transaction has not been completed
        // correctly") until the outermost one ends. Database isolation rolls the rules back anyway.
        $this->cleanRuleCache();
        parent::tearDown();
    }

    /**
     * @dataProvider invalidRules
     * @param array<string, mixed> $data
     * @param string[] $fields Any one of them must be named
     * @return void
     */
    #[DataProvider('invalidRules')]
    public function testAnInvalidRuleIsRefusedNamingTheField(array $data, array $fields): void
    {
        $prefix = 'ac12-' . uniqid() . '/';
        $data   = $this->withPrefix($data, $prefix);

        $messages = $this->refusal(fn () => $this->rule($data));

        $this->assertFieldNamed($fields, $messages);
        $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string[]}>
     */
    public static function invalidRules(): array
    {
        return [
            'self-loop' => [
                ['request_path' => '{p}loop', 'target_path' => '{p}loop'],
                ['target_path', 'request_path'],
            ],
            'self-loop after normalising' => [
                ['request_path' => '{p}loop', 'target_path' => '/{p}loop/'],
                ['target_path', 'request_path'],
            ],
            'empty path' => [
                ['request_path' => '', 'target_path' => '{p}new'],
                ['request_path'],
            ],
            'path of slashes only' => [
                ['request_path' => '//', 'target_path' => '{p}new'],
                ['request_path'],
            ],
            'path over 255 characters' => [
                ['request_path' => '{p}' . str_repeat('a', 256), 'target_path' => '{p}new'],
                ['request_path'],
            ],
            'bad type' => [
                ['request_path' => '{p}old', 'target_path' => '{p}new', 'redirect_type' => 303],
                ['redirect_type'],
            ],
            '$n overflow' => [
                ['request_path' => '{p}old/*', 'target_path' => '{p}new/$1/$2'],
                ['target_path'],
            ],
            'six stars' => [
                ['request_path' => '{p}*/a*/b*/c*/d*/e*', 'target_path' => '{p}new'],
                ['request_path'],
            ],
            'bare star, always-apply' => [
                ['request_path' => '*', 'target_path' => '{p}new', 'not_found_only' => false],
                ['request_path', 'not_found_only'],
            ],
            'store_ids empty' => [
                ['request_path' => '{p}old', 'target_path' => '{p}new', 'store_ids' => []],
                ['store_ids'],
            ],
            'store_ids never set' => [
                ['request_path' => '{p}old', 'target_path' => '{p}new', 'store_ids' => null],
                ['store_ids'],
            ],
            'expires_at in the past' => [
                ['request_path' => '{p}old', 'target_path' => '{p}new', 'expires_at' => '2000-01-01 00:00:00'],
                ['expires_at'],
            ],
        ];
    }

    /**
     * A second rule for the same path, store view and source is refused, naming the first rule.
     *
     * @return void
     */
    public function testADuplicateIsRefusedNamingTheRuleAlreadyThere(): void
    {
        $prefix = 'ac12-' . uniqid() . '/';
        $first  = $this->rule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);

        $messages = $this->refusal(fn () => $this->rule([
            'request_path' => $prefix . 'old',
            'target_path'  => $prefix . 'other',
        ]));

        $this->assertFieldNamed(['request_path', 'store_ids'], $messages);
        $this->assertMatchesRegularExpression(
            '/\b' . (int) $first->getRedirectId() . '\b/',
            implode(' | ', $messages),
            'The message names the rule already there.'
        );
        $this->assertCount(1, $this->rulesUnder($prefix));
    }

    /**
     * The limits are not stricter than §6.4: five `*` (`**` collapsing to one) and a bare `*` on a
     * not-found-only rule are allowed.
     *
     * @return void
     */
    public function testTheLimitsThemselvesAreAllowed(): void
    {
        $prefix = 'ac12-' . uniqid() . '/';

        $five = $this->rule(['request_path' => $prefix . '*/a*/b*/c**/d*', 'target_path' => $prefix . 'new/$5']);
        $bare = $this->rule(['request_path' => '*', 'target_path' => $prefix . 'new', 'not_found_only' => true]);

        $this->assertNotNull($five->getRedirectId());
        $this->assertNotNull($bare->getRedirectId());
    }

    /**
     * Run a save that must be refused, and return every message of the InputException.
     *
     * @param callable $save
     * @return string[]
     */
    private function refusal(callable $save): array
    {
        try {
            $save();
        } catch (InputException $exception) {
            $messages = [$exception->getMessage()];
            foreach ($exception->getErrors() as $error) {
                $messages[] = $error->getMessage();
            }

            return $messages;
        } catch (LocalizedException $exception) {
            $this->fail(\sprintf(
                'Refused with %s, not an InputException (REST answers 400 only for that): %s',
                \get_class($exception),
                $exception->getMessage()
            ));
        }
        $this->fail('The rule was saved.');
    }

    /**
     * Assert that one of the fields is named in one of the messages.
     *
     * @param string[] $fields
     * @param string[] $messages
     * @return void
     */
    private function assertFieldNamed(array $fields, array $messages): void
    {
        $text = implode(' | ', $messages);
        foreach ($fields as $field) {
            if (str_contains($text, $field)) {
                $this->addToAssertionCount(1);
                return;
            }
        }
        $this->fail(\sprintf('None of "%s" is named in: %s', implode('", "', $fields), $text));
    }

    /**
     * Replace {p} with the prefix in every string value.
     *
     * @param array<string, mixed> $data
     * @param string $prefix
     * @return array<string, mixed>
     */
    private function withPrefix(array $data, string $prefix): array
    {
        return array_map(
            static fn ($value) => \is_string($value) ? str_replace('{p}', $prefix, $value) : $value,
            $data
        );
    }
}

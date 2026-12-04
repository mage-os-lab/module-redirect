<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Api\RedirectRepositoryInterface;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §9 Phase 3b: the validator (build detail A) refuses a negative or non-integer priority;
 * (item 2) it keeps refusing a 303, through the repository and through REST's input processing.
 *
 * Isolated like Ac12: a refused save may roll back a nested transaction, so tearDown() does not
 * delete through the database.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac3bValidationTest extends TestCase
{
    use ManagesRules;
    use PriorityRules;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->cleanRuleCache();
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testANegativePriorityIsRefusedNamingTheField(): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        $rule   = $this->newRule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);
        $rule->setSortOrder(-1);

        $messages = $this->refusal(fn () => $this->rules()->save($rule));

        $this->assertStringContainsString('"Priority"', $messages);
        $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
    }

    /**
     * A value that is not a whole number. The typed setter takes an int, so these are set as data, the
     * way a loosely typed caller would hand them over.
     *
     * @dataProvider nonIntegers
     * @param mixed $value
     * @return void
     */
    #[DataProvider('nonIntegers')]
    public function testANonIntegerPriorityIsRefused(mixed $value): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        $rule   = $this->newRule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);
        $rule->setData('sort_order', $value);

        $messages = $this->refusal(fn () => $this->rules()->save($rule));

        $this->assertStringContainsString('"Priority"', $messages);
        $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function nonIntegers(): array
    {
        return ['decimal string' => ['1.5'], 'text' => ['abc'], 'float' => [2.5]];
    }

    /**
     * REST: a text value is refused somewhere between the JSON and a stored rule.
     *
     * @return void
     */
    public function testRestRefusesATextPriority(): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        try {
            $arguments = Bootstrap::getObjectManager()->get(ServiceInputProcessor::class)->process(
                RedirectRepositoryInterface::class,
                'save',
                ['redirect' => [
                    'request_path' => $prefix . 'old',
                    'target_path'  => $prefix . 'new',
                    'store_ids'    => [0],
                    'sort_order'   => 'abc',
                ]]
            );
            $this->rules()->save(...$arguments);
            $this->fail('The rule was saved.');
        } catch (LocalizedException) {
            $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
        }
    }

    /**
     * Every save path refuses 303; here the repository, which admin, REST and import all use.
     *
     * @return void
     */
    public function testTheRepositoryRefuses303NamingRedirectType(): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        $rule   = $this->newRule([
            'request_path'  => $prefix . 'old',
            'target_path'   => $prefix . 'new',
            'redirect_type' => 303,
        ]);

        $messages = $this->refusal(fn () => $this->rules()->save($rule));

        $this->assertStringContainsString('redirect_type', $messages);
        $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
    }

    /**
     * REST: a 303 in the body is a 400-class refusal (InputException), as any other bad type.
     *
     * @return void
     */
    public function testRestRefuses303(): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        $arguments = Bootstrap::getObjectManager()->get(ServiceInputProcessor::class)->process(
            RedirectRepositoryInterface::class,
            'save',
            ['redirect' => [
                'request_path'  => $prefix . 'old',
                'target_path'   => $prefix . 'new',
                'redirect_type' => 303,
                'store_ids'     => [0],
            ]]
        );

        $messages = $this->refusal(fn () => $this->rules()->save(...$arguments));

        $this->assertStringContainsString('redirect_type', $messages);
        $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');
    }

    /**
     * An existing hand-written 303 is not accepted back on a save either: saving the rule as it is
     * (a 303 in the model) is refused.
     *
     * @return void
     */
    public function testSavingAnExistingHandWritten303AsItIsIsRefused(): void
    {
        $prefix = 'ac3b-' . uniqid() . '/';
        $saved  = $this->rule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);
        $this->writeRedirectTypeDirectly((int) $saved->getRedirectId(), 303);
        $reloaded = $this->rules()->getById((int) $saved->getRedirectId());
        $this->assertSame(303, $reloaded->getRedirectType(), 'Precondition: the row holds 303.');

        $reloaded->setComment('touched');
        $messages = $this->refusal(fn () => $this->rules()->save($reloaded));

        $this->assertStringContainsString('redirect_type', $messages);
    }

    /**
     * Run a save that must be refused with an InputException; return its messages in one string.
     *
     * @param callable $save
     * @return string
     */
    private function refusal(callable $save): string
    {
        try {
            $save();
        } catch (InputException $exception) {
            $messages = [$exception->getMessage()];
            foreach ($exception->getErrors() as $error) {
                $messages[] = $error->getMessage();
            }

            return implode(' | ', $messages);
        } catch (LocalizedException $exception) {
            $this->fail(\sprintf(
                'Refused with %s, not an InputException: %s',
                \get_class($exception),
                $exception->getMessage()
            ));
        }
        $this->fail('The rule was saved.');
    }
}

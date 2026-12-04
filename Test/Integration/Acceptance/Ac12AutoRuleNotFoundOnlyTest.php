<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;

/**
 * PLAN-I §2 / Phase 2 gap (belongs with AC-12 and AC-26): automatic rules are 404-only, so the
 * repository refuses `source = auto` with `not_found_only = 0`, as an InputException naming the field
 * (REST answers 400 only for that). The same rule with `not_found_only = 1` is saved.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class Ac12AutoRuleNotFoundOnlyTest extends TestCase
{
    use ManagesRules;

    /**
     * No deleteRules(): a refused save rolls back a nested transaction (see Ac12ValidationTest);
     * database isolation rolls everything back.
     *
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
    public function testAnAutomaticRuleThatAlwaysAppliesIsRefused(): void
    {
        $prefix = 'ac12a-' . uniqid() . '/';

        try {
            $this->rule([
                'request_path'   => $prefix . 'old',
                'target_path'    => $prefix . 'new',
                'source'         => 'auto',
                'not_found_only' => false,
            ]);
        } catch (InputException $exception) {
            $text = $exception->getMessage();
            foreach ($exception->getErrors() as $error) {
                $text .= ' | ' . $error->getMessage();
            }
            $this->assertTrue(
                str_contains($text, 'not_found_only') || str_contains($text, 'source'),
                'The message names not_found_only or source: ' . $text
            );
            $this->assertSame([], $this->rulesUnder($prefix), 'Nothing was stored.');

            return;
        } catch (LocalizedException $exception) {
            $this->fail(\sprintf('Refused with %s, not an InputException.', \get_class($exception)));
        }
        $this->fail('The always-apply automatic rule was saved.');
    }

    /**
     * The control: the same rule, not-found-only, is accepted.
     *
     * @return void
     */
    public function testAnAutomaticNotFoundOnlyRuleIsSaved(): void
    {
        $prefix = 'ac12a-' . uniqid() . '/';

        $saved = $this->rule([
            'request_path'   => $prefix . 'old',
            'target_path'    => $prefix . 'new',
            'source'         => 'auto',
            'not_found_only' => true,
        ]);

        $this->assertNotNull($saved->getRedirectId());
        $this->assertSame('auto', $this->rules()->getById((int) $saved->getRedirectId())->getSource());
    }
}

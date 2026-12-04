<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Console\Cli;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Console\Command\TestCommand;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PLAN-I §7 AC-39: `redirect:test` counts nothing.
 *
 * The command (B4, wave 2; §6.3: `redirect:test <url> [--store=<code>]`) asks the matcher and prints
 * the answer; it serves nothing, so the rule's hits stay at 0. So that "counts nothing" can't pass
 * because the command matched nothing, the output must hold the rule's Location.
 *
 * §6.14: `redirect:test <url> [--store=<code>|-s <code>]`, exit 0 when a rule applies, 1 when none,
 * 2 on bad input. The output format is not fixed, so the Location is searched for in it as is.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac39CommandCountsNothingTest extends TestCase
{
    use ManagesRules;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->cleanRuleCache();
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testRedirectTestCountsNothing(): void
    {
        $prefix = 'ac39-' . uniqid() . '/';
        $rule   = $this->rule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);
        $store  = Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $base   = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK);

        $tester = new CommandTester(Bootstrap::getObjectManager()->create(TestCommand::class));
        $exit   = $tester->execute(['url' => $base . $prefix . 'old', '--store' => $store->getCode()]);

        $this->assertSame(Cli::RETURN_SUCCESS, $exit, $tester->getDisplay());
        $this->assertStringContainsString($base . $prefix . 'new', $tester->getDisplay(), 'The rule answered.');
        $this->assertSame(0, $this->rules()->getById((int) $rule->getRedirectId())->getHits());
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Console\Command;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Console\Command\TestCommand;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `redirect:test` against the real matcher and database: exit 0 when a rule applies, 1 when none
 * does, 2 for input it refuses; and the command is built with the real proxies from etc/di.xml.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class TestCommandTest extends TestCase
{
    use ManagesRules;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->cleanRuleCache();
    }

    public function testExitCodes(): void
    {
        $prefix = 'cmd-' . uniqid() . '/';
        $this->rule(['request_path' => $prefix . 'old', 'target_path' => $prefix . 'new']);
        $store = Bootstrap::getObjectManager()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $base  = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK);
        $tester = new CommandTester(Bootstrap::getObjectManager()->create(TestCommand::class));

        $this->assertSame(0, $tester->execute(['url' => '/' . $prefix . 'old']), $tester->getDisplay());
        $this->assertStringContainsString($base . $prefix . 'new', $tester->getDisplay());
        $this->assertSame(1, $tester->execute(['url' => '/' . $prefix . 'nothing-here']), $tester->getDisplay());
        $this->assertSame(2, $tester->execute(['url' => ' ']));
        $this->assertSame(2, $tester->execute(['url' => '/old', '--store' => 'no_such_store_view']));
    }
}

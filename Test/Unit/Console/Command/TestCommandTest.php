<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Console\Command\TestCommand;
use MageOS\Redirect\Ui\TestUrl\Inspector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `redirect:test`: the exit code says whether a rule applies, and building the command touches
 * neither the matcher nor the stores (it is built when bin/magento starts, `setup:install` included).
 */
class TestCommandTest extends TestCase
{
    public function testBuildingAndDescribingTheCommandReadsNothing(): void
    {
        $inspector = $this->createMock(Inspector::class);
        $inspector->expects($this->never())->method($this->anything());
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects($this->never())->method($this->anything());

        $command = new TestCommand($inspector, $storeManager);

        $this->assertSame('redirect:test', $command->getName());
        $this->assertNotSame('', $command->getDescription());
        $this->assertTrue($command->getDefinition()->hasArgument('url'));
        $this->assertTrue($command->getDefinition()->hasOption('store'));
        $this->assertStringContainsString('Exit code 0', $command->getHelp());
    }

    public function testAMatchExitsZeroAndPrintsTheExplanation(): void
    {
        $tester = $this->tester($this->report(true), $this->storeManager(['french' => 4]));

        $exit = $tester->execute(['url' => '/old', '--store' => 'french']);

        $this->assertSame(TestCommand::EXIT_MATCHED, $exit);
        $this->assertStringContainsString('Address: /old', $tester->getDisplay());
        $this->assertStringContainsString('Rule: #5 old', $tester->getDisplay());
        $this->assertStringContainsString('Result: sent', $tester->getDisplay());
    }

    public function testNoMatchExitsOne(): void
    {
        $tester = $this->tester($this->report(false), $this->storeManager([]));

        $this->assertSame(TestCommand::EXIT_NO_MATCH, $tester->execute(['url' => '/old']));
    }

    public function testTheStoreOptionPicksTheStoreViewAndTheDefaultIsUsedWithout(): void
    {
        $asked     = [];
        $inspector = $this->createStub(Inspector::class);
        $inspector->method('inspect')->willReturnCallback(
            function (string $url, int $storeId) use (&$asked): array {
                $asked[] = $storeId;

                return $this->report(false);
            }
        );
        $tester = new CommandTester(new TestCommand($inspector, $this->storeManager(['french' => 4], 1)));

        $tester->execute(['url' => '/old', '--store' => 'french']);
        $tester->execute(['url' => '/old']);

        $this->assertSame([4, 1], $asked);
    }

    public function testAnUnknownStoreViewCodeExitsTwoAndMatchesNothing(): void
    {
        $inspector = $this->createMock(Inspector::class);
        $inspector->expects($this->never())->method('inspect');
        $tester = new CommandTester(new TestCommand($inspector, $this->storeManager([])));

        $exit = $tester->execute(['url' => '/old', '--store' => 'nope']);

        $this->assertSame(TestCommand::EXIT_BAD_INPUT, $exit);
        $this->assertStringContainsString('no store with the code "nope"', $tester->getDisplay());
    }

    public function testRefusedInputExitsTwo(): void
    {
        $inspector = $this->createStub(Inspector::class);
        $inspector->method('inspect')->willThrowException(new LocalizedException(__('Enter the address.')));
        $tester = new CommandTester(new TestCommand($inspector, $this->storeManager([])));

        $this->assertSame(TestCommand::EXIT_BAD_INPUT, $tester->execute(['url' => ' ']));
        $this->assertStringContainsString('Enter the address.', $tester->getDisplay());
    }

    public function testRulePathsAreNotReadAsConsoleStyleTags(): void
    {
        $report = $this->report(true);
        $report['stages'][0]['rule_path'] = '<error>x</error>';
        $tester = $this->tester($report, $this->storeManager([]));

        $tester->execute(['url' => '/old'], ['decorated' => true]);

        $this->assertStringContainsString('<error>x</error>', $tester->getDisplay());
    }

    public function testTheOutputIsExactLineByLine(): void
    {
        $report = $this->report(true);
        $report['stages'][0]['notes']      = ['A note.', 'Another <note>.'];
        $report['stages'][0]['considered'] = [
            ['redirect_id' => 5, 'request_path' => 'old', 'description' => 'Exact rule. This rule applies.'],
            ['redirect_id' => 6, 'request_path' => 'o*', 'description' => 'Wildcard rule. Skipped.'],
        ];
        $inspector = $this->createStub(Inspector::class);
        $inspector->method('inspect')->willReturn($report);
        $lines  = [];
        $output = $this->createStub(OutputInterface::class);
        $output->method('writeln')->willReturnCallback(
            static function ($message) use (&$lines): void {
                $lines[] = $message;
            }
        );

        $exit = (new TestCommand($inspector, $this->storeManager([])))->run(new ArrayInput(['url' => '/old']), $output);

        $this->assertSame(TestCommand::EXIT_MATCHED, $exit);
        $this->assertSame(
            [
                'Address: /old',
                '',
                '<info>Always-apply rules</info>',
                '  Verdict.',
                '  Rule: #5 old',
                '  A note.',
                '  Another \\<note\\>.',
                '  - Rule #5 "old": Exact rule. This rule applies.',
                '  - Rule #6 "o*": Wildcard rule. Skipped.',
                '',
                '<info>Not found</info>',
                '  Verdict.',
                '  Rule: #5 old',
                '',
                'Result: sent.',
            ],
            $lines
        );
    }

    public function testARefusalIsPrintedAsOneErrorLineAndTheUrlMayArriveAsANumber(): void
    {
        $asked     = [];
        $inspector = $this->createStub(Inspector::class);
        $inspector->method('inspect')->willReturnCallback(
            static function (string $url) use (&$asked): array {
                $asked[] = $url;

                throw new LocalizedException(__('Enter <the> address.'));
            }
        );
        $lines  = [];
        $output = $this->createStub(OutputInterface::class);
        $output->method('writeln')->willReturnCallback(
            static function ($message) use (&$lines): void {
                $lines[] = $message;
            }
        );

        $exit = (new TestCommand($inspector, $this->storeManager([])))->run(new ArrayInput(['url' => 123]), $output);

        $this->assertSame(TestCommand::EXIT_BAD_INPUT, $exit);
        $this->assertSame(['<error>Enter \\<the\\> address.</error>'], $lines);
        $this->assertSame(['123'], $asked);
    }

    public function testARuleWithoutAPathIsStillNamedByItsId(): void
    {
        $report = $this->report(true);
        $report['stages'][0]['rule_path'] = null;
        $tester = $this->tester($report, $this->storeManager([]));

        $tester->execute(['url' => '/old']);

        $this->assertStringContainsString("  Rule: #5 \n", $tester->getDisplay());
    }

    public function testWithNoStoreViewAtAllTheCommandSaysToChooseOne(): void
    {
        $inspector = $this->createMock(Inspector::class);
        $inspector->expects($this->never())->method('inspect');
        $tester = new CommandTester(new TestCommand($inspector, $this->storeManager([], null)));

        $this->assertSame(TestCommand::EXIT_BAD_INPUT, $tester->execute(['url' => '/old']));
        $this->assertStringContainsString('There is no default store; choose one with --store.', $tester->getDisplay());
    }

    /**
     * @param array<string, mixed> $report
     * @param StoreManagerInterface $storeManager
     * @return CommandTester
     */
    private function tester(array $report, StoreManagerInterface $storeManager): CommandTester
    {
        $inspector = $this->createStub(Inspector::class);
        $inspector->method('inspect')->willReturn($report);

        return new CommandTester(new TestCommand($inspector, $storeManager));
    }

    /**
     * @param array<string, int> $codes Store view IDs by code
     * @param int|null $default The default store view's ID
     * @return StoreManagerInterface
     */
    private function storeManager(array $codes, ?int $default = 1): StoreManagerInterface
    {
        $manager = $this->createStub(StoreManagerInterface::class);
        $manager->method('getStore')->willReturnCallback(
            function (string $code) use ($codes): Store {
                if (!isset($codes[$code])) {
                    throw new NoSuchEntityException();
                }
                $store = $this->createStub(Store::class);
                $store->method('getId')->willReturn((string) $codes[$code]);

                return $store;
            }
        );
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn((string) $default);
        $manager->method('getDefaultStoreView')->willReturn($default === null ? null : $store);

        return $manager;
    }

    /**
     * @param bool $matched
     * @return array<string, mixed>
     */
    private function report(bool $matched): array
    {
        $stage = [
            'stage' => 'always', 'title' => 'Always-apply rules', 'verdict' => 'Verdict.', 'matched' => $matched,
            'redirect_id' => $matched ? 5 : null, 'rule_path' => $matched ? 'old' : null,
            'status_code' => $matched ? 301 : null, 'location' => $matched ? 'https://x/new' : null,
            'notes' => [], 'considered' => [],
        ];

        return [
            'lookup'     => ['Address: /old'],
            'stages'     => [$stage, ['title' => 'Not found'] + $stage],
            'conclusion' => 'Result: sent.',
            'matched'    => $matched,
        ];
    }
}

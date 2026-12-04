<?php

declare(strict_types=1);

namespace MageOS\Redirect\Console\Command;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Ui\TestUrl\Inspector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento redirect:test <url> [--store=<code>]`: what the storefront would do with a URL.
 *
 * It prints the same explanation as the admin's Test a URL page (Ui\TestUrl\Inspector), counts no
 * hits and changes nothing. Exit code 0: a rule applies; 1: none does; 2: the input was refused (an
 * empty URL, an unknown store view).
 *
 * Every console command is constructed when bin/magento starts, `setup:install` included, when no
 * store exists yet. So the command's dependencies are proxies (etc/di.xml), configure() is static
 * and reads nothing, and the text that depends on the installation lives in getHelp(), which runs
 * only for `--help`.
 */
class TestCommand extends Command
{
    public const NAME = 'redirect:test';

    public const ARGUMENT_URL = 'url';

    public const OPTION_STORE = 'store';

    public const EXIT_MATCHED  = 0;
    public const EXIT_NO_MATCH = 1;
    public const EXIT_BAD_INPUT = 2;

    /**
     * @param Inspector $inspector Injected as a proxy: it reaches the matcher and the database
     * @param StoreManagerInterface $storeManager Injected as a proxy: no store exists at install
     */
    public function __construct(
        private readonly Inspector $inspector,
        private readonly StoreManagerInterface $storeManager
    ) {
        parent::__construct();
    }

    /**
     * Name, arguments and options. Static on purpose; see the class comment.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName(self::NAME)
            ->setDescription('Shows what the storefront would do with a URL: which redirect rule applies')
            ->addArgument(self::ARGUMENT_URL, InputArgument::REQUIRED, 'A full URL, or a path such as /old-page.html')
            ->addOption(
                self::OPTION_STORE,
                's',
                InputOption::VALUE_REQUIRED,
                'Store code (default: the default store)'
            );
    }

    /**
     * The long help: what the command shows and its exit codes.
     *
     * @return string
     */
    public function getHelp(): string
    {
        return <<<'HELP'
            Asks the redirect matcher what a visitor requesting the URL would get, and why, in both
            stages: always-apply rules, and not-found-only rules (which apply only when Magento has
            no page there). Nothing is counted and nothing is changed.

            Examples:
              bin/magento redirect:test /old-page.html
              bin/magento redirect:test "https://shop.example/old-category/shoes?a=1" --store=french

            Exit code 0: a rule applies. 1: no rule applies. 2: the URL or store code was refused.
            HELP;
    }

    /**
     * Print the explanation and return the exit code.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $storeId = $this->storeId($input->getOption(self::OPTION_STORE));
            $report  = $this->inspector->inspect((string) $input->getArgument(self::ARGUMENT_URL), $storeId);
        } catch (LocalizedException $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');

            return self::EXIT_BAD_INPUT;
        }

        foreach ($report['lookup'] as $line) {
            $output->writeln(OutputFormatter::escape($line));
        }
        foreach ($report['stages'] as $stage) {
            $output->writeln('');
            $output->writeln('<info>' . OutputFormatter::escape($stage['title']) . '</info>');
            $output->writeln('  ' . OutputFormatter::escape($stage['verdict']));
            if ($stage['redirect_id'] !== null) {
                $output->writeln('  ' . OutputFormatter::escape(
                    (string) __('Rule: #%1 %2', $stage['redirect_id'], (string) $stage['rule_path'])
                ));
            }
            foreach ($stage['notes'] as $note) {
                $output->writeln('  ' . OutputFormatter::escape($note));
            }
            foreach ($stage['considered'] as $rule) {
                $output->writeln('  ' . OutputFormatter::escape((string) __(
                    '- Rule #%1 "%2": %3',
                    $rule['redirect_id'],
                    $rule['request_path'],
                    $rule['description']
                )));
            }
        }
        $output->writeln('');
        $output->writeln(OutputFormatter::escape($report['conclusion']));

        return $report['matched'] ? self::EXIT_MATCHED : self::EXIT_NO_MATCH;
    }

    /**
     * The store view ID for the `--store` code, or the default store view's.
     *
     * @param mixed $code
     * @throws LocalizedException An unknown code, or no store view at all
     * @return int
     */
    private function storeId(mixed $code): int
    {
        if (\is_string($code) && $code !== '') {
            try {
                return (int) $this->storeManager->getStore($code)->getId();
            } catch (NoSuchEntityException) {
                throw new LocalizedException(__('There is no store with the code "%1".', $code));
            }
        }

        $default = $this->storeManager->getDefaultStoreView();
        if ($default === null) {
            throw new LocalizedException(__('There is no default store; choose one with --store.'));
        }

        return (int) $default->getId();
    }
}

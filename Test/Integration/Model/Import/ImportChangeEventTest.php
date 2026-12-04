<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Import;

use Magento\ImportExport\Model\Import;
use PHPUnit\Framework\TestCase;

/**
 * An import ends in exactly one `mageos_redirect_rules_changed` carrying every rule it changed
 * (PLAN-I §6.13), and a file that changes nothing dispatches none.
 *
 * Database isolation is off, so saves really commit and the commit events run as they do for a
 * merchant; inside the test's own transaction they never would. Only Add/Update is used here: Replace
 * would delete every other manual rule in a database this test does not own. Every rule is removed in
 * tearDown() through the repository.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class ImportChangeEventTest extends TestCase
{
    use RunsImports;

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source',
    ];

    /**
     * @var ImportRulesChangedSpy|null
     */
    private ?ImportRulesChangedSpy $spy = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->startRunning();
        $this->spy = ImportRulesChangedSpy::listen();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->finishRunning();
        $this->spy = null;
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testThreeCreatesAndAnUpdateAreOneEventWithAllFourChanges(): void
    {
        $this->saveRule('existing', ['target_path' => 'before']);
        $this->spy?->forget();

        $result = $this->runImport(self::COLUMNS, [
            $this->row('existing', ['target' => 'after']),
            $this->row('one'),
            $this->row('two'),
            $this->row('three'),
        ], Import::BEHAVIOR_APPEND);

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $received = $this->spy?->received() ?? [];
        $this->assertCount(1, $received, 'An import must dispatch one event, not one per rule.');
        $paths = array_map(
            static fn (array $change): ?string => $change['after']['request_path'] ?? null,
            $received[0]->getChanges()
        );
        sort($paths);
        $this->assertSame(
            [$this->prefix . 'existing', $this->prefix . 'one', $this->prefix . 'three', $this->prefix . 'two'],
            $paths
        );
    }

    /**
     * @return void
     */
    public function testAFileThatChangesNothingDispatchesNoEvent(): void
    {
        $this->saveRule('same', ['target_path' => 'unchanged']);
        $this->spy?->forget();

        $result = $this->runImport(
            self::COLUMNS,
            [$this->row('same', ['target' => 'unchanged'])],
            Import::BEHAVIOR_APPEND
        );

        $this->assertTrue($result['imported']);
        $this->assertSame([], $this->spy?->received());
    }

    /**
     * @return void
     */
    public function testARefusedFileDispatchesNoEvent(): void
    {
        $result = $this->runImport(
            self::COLUMNS,
            [$this->row('good'), $this->row('bad', ['redirect_type' => '999'])],
            Import::BEHAVIOR_APPEND
        );

        $this->assertFalse($result['valid']);
        $this->assertSame([], $this->spy?->received());
    }
}

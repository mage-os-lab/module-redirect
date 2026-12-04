<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Model\Export;

use Magento\ImportExport\Model\Import;
use MageOS\Redirect\Test\Integration\Model\Import\RunsImports;
use PHPUnit\Framework\TestCase;

/**
 * The export through core's Export model: its filters, spreadsheet-safe cells, and that what it
 * writes imports back unchanged.
 *
 * Database isolation is on: the round trip uses Replace, which must roll back with the test.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ExportTest extends TestCase
{
    use RunsImports;

    private const COLUMNS = [
        'request_path', 'target', 'redirect_type', 'store_view_code', 'not_found_only', 'is_active', 'expires_at',
        'comment', 'source', 'sort_order',
    ];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->startRunning();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->finishRunning();
        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testTheHeaderIsTheNineColumnsAndFlagsAreOneAndZero(): void
    {
        $this->saveRule('a', ['not_found_only' => true, 'redirect_type' => 302]);

        [$header, $rows] = $this->runExport(['request_path' => $this->prefix]);

        $this->assertSame(self::COLUMNS, $header);
        $this->assertCount(1, $rows);
        $this->assertSame('1', $rows[0]['not_found_only']);
        $this->assertSame('1', $rows[0]['is_active']);
        $this->assertSame('302', $rows[0]['redirect_type']);
        $this->assertSame('all', $rows[0]['store_view_code']);
    }

    /**
     * @return void
     */
    public function testEachFilterNarrowsTheRules(): void
    {
        $this->saveRule('plain');
        $this->saveRule('gone-auto', ['source' => 'auto', 'not_found_only' => true]);
        $this->saveRule('only-404', ['not_found_only' => true]);
        $this->saveRule('one-store', ['store_ids' => [$this->defaultStoreId()]]);
        $filter = ['request_path' => $this->prefix];

        $paths = fn (array $extra): array => array_column($this->runExport($extra + $filter)[1], 'request_path');

        $this->assertSame([$this->prefix . 'gone-auto'], $paths(['source' => 'auto']));
        // Automatic rules are always not-found-only, so the filter keeps `gone-auto` too and still
        // leaves out the two always-apply rules.
        $this->assertEqualsCanonicalizing(
            [$this->prefix . 'gone-auto', $this->prefix . 'only-404'],
            $paths(['not_found_only' => '1'])
        );
        $this->assertSame(
            [$this->prefix . 'one-store'],
            $paths(['store_view_code' => (string) $this->defaultStoreId()])
        );
        $this->assertCount(3, $paths(['store_view_code' => '0']), 'Store "0" is the rules for all store views.');
        $this->assertCount(4, $paths(['hits' => ['0', '']]), 'Unserved rules have 0 hits.');
        $this->assertSame([], $paths(['hits' => ['1', '']]));
        $this->assertSame([], $paths(['is_active' => '0']));
        $this->assertSame([], $paths(['request_path' => $this->prefix . 'nope']));
    }

    /**
     * Core's writer puts a space before `=`, `+`, `-`; this module does the same for `@`, tab and
     * carriage return, and nothing is escaped twice. Import takes the space off again.
     *
     * @return void
     */
    public function testFormulaCharactersAreNeutralisedOnceAndComeBackOnImport(): void
    {
        $comments = ['=SUM(1)', '+1', '- moved', '@user', "\tindented"];
        foreach ($comments as $i => $comment) {
            $this->saveRule('f' . $i, ['comment' => $comment]);
        }

        [$header, $rows] = $this->runExport(['request_path' => $this->prefix]);
        $exported = array_column($rows, 'comment', 'request_path');
        foreach ($comments as $i => $comment) {
            $this->assertSame(' ' . $comment, $exported[$this->prefix . 'f' . $i], 'Exactly one space.');
        }

        $result = $this->runImport($header, $rows, Import::BEHAVIOR_APPEND);
        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        foreach ($comments as $i => $comment) {
            $this->assertSame($comment, $this->ruleAt('f' . $i)->getComment());
        }
    }

    /**
     * @return void
     */
    public function testExportThenImportReplaceLeavesTheRulesAsTheyWere(): void
    {
        $expires = gmdate('Y-m-d H:i:s', (int) strtotime('+30 days'));
        $this->saveRule('a', ['comment' => 'Moved, "for good"']);
        $this->saveRule('w/*', ['target_path' => 'new/$1', 'not_found_only' => true, 'redirect_type' => 308]);
        $this->saveRule('s', ['store_ids' => [$this->defaultStoreId()]]);
        $this->saveRule('auto', ['source' => 'auto', 'not_found_only' => true]);
        $rule = $this->ruleAt('a');
        $rule->setExpiresAt($expires);
        $this->repository()->save($rule);
        $before = $this->describe();

        [$header, $rows] = $this->runExport(['request_path' => $this->prefix]);
        $result = $this->runImport($header, $rows, Import::BEHAVIOR_REPLACE);

        $this->assertTrue($result['imported'], json_encode($result['errors']) ?: '');
        $this->assertSame($before, $this->describe());
        $this->assertSame($expires, $this->ruleAt('a')->getExpiresAt());
        $this->assertSame(0, $result['import']->getCreatedItemsCount());
        $this->assertSame(0, $result['import']->getUpdatedItemsCount(), 'Nothing changed, nothing rewritten.');
        $this->assertSame(0, $result['import']->getDeletedItemsCount());
    }

    /**
     * @return array<string, array<int|string, mixed>>
     */
    private function describe(): array
    {
        return array_map(static fn ($rule): array => [
            $rule->getRedirectId(),
            $rule->getTargetType(),
            $rule->getTargetPath(),
            $rule->getRedirectType(),
            $rule->getNotFoundOnly(),
            $rule->getIsActive(),
            $rule->getExpiresAt(),
            $rule->getComment(),
            $rule->getStoreIds(),
        ], $this->rulesUnder());
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\TestFramework\Fixture\DataFixture;
use MageOS\Redirect\Test\Integration\Fixture\SeoTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-34, a long-lived process: several generations in one process with a rule saved or
 * deleted in between — each file reflects the rules as they then are.
 *
 * Seo's queue consumer generates sitemaps in a process that may never reset request state. Nothing
 * here resets anything between generations (no request boundary is simulated); the "Redirect Rules"
 * cache type is on, so a stale cached "this store view has no rules" or compiled pattern list would
 * show.
 *
 * A save in the same process also runs the cache-clean observer, so this proves `PathChecker` holds
 * no request-scoped memo (it would catch a `PatternIndex::get()` kept in a property), not that the
 * checker survives "another process saved the rule", which no cache clean reaches here.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache mageos_redirect enabled
 */
class Ac34LongLivedProcessTest extends SeoTestCase
{
    /**
     * What the store view held before the first generation, and the kind of rule saved after it.
     *
     * @return array<string, array{0: bool, 1: bool}>
     */
    public static function histories(): array
    {
        return [
            'no rules yet, exact rule saved'          => [false, false],
            'no rules yet, wildcard rule saved'       => [false, true],
            'a warm wildcard index, exact rule saved' => [true, false],
            'a warm wildcard index, wildcard saved'   => [true, true],
        ];
    }

    /**
     * @dataProvider histories
     * @param bool $warmIndex Whether an unrelated always-apply wildcard rule exists from the start
     * @param bool $wildcard Whether the rule saved between generations is a pattern
     * @return void
     */
    #[DataProvider('histories')]
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testTheSecondFileReflectsARuleSavedBetweenGenerations(bool $warmIndex, bool $wildcard): void
    {
        $this->selectSeoGenerator();
        $storeId = $this->defaultStoreId();
        $path    = $this->entityPath('product', $this->fixtureId('product'), $storeId);
        if ($warmIndex) {
            $this->rule([
                'request_path' => $this->prefix . 'unrelated/*',
                'target_path'  => 'x',
                'store_ids'    => [$storeId],
            ]);
        }

        $first = $this->locs($this->generateFor($storeId, '_1'));
        $this->assertCount(1, $this->locsOf($first, $path), 'First generation: the product is listed.');

        $rule = $this->rule([
            'request_path' => $wildcard ? substr($path, 0, -2) . '*' : $path,
            'target_path'  => $this->prefix . 'target',
            'store_ids'    => [$storeId],
        ]);
        $second = $this->locs($this->generateFor($storeId, '_2'));
        $this->assertSame([], $this->locsOf($second, $path), 'Second generation: the rule is reflected.');
        $this->assertSame(array_values(array_diff($first, $this->locsOf($first, $path))), $second);

        $this->rules()->deleteById((int) $rule->getRedirectId());
        $third = $this->locs($this->generateFor($storeId, '_3'));
        $this->assertSame($first, $third, 'Third generation: the rule is gone, the URL is back.');
    }

    /**
     * The same, for the module's switch: turned off between generations, the URL is listed again.
     *
     * @return void
     */
    #[DataFixture(ProductFixture::class, as: 'product')]
    public function testTheSecondFileReflectsTheSwitchTurnedOffBetweenGenerations(): void
    {
        $this->selectSeoGenerator();
        $storeId = $this->defaultStoreId();
        $path    = $this->entityPath('product', $this->fixtureId('product'), $storeId);
        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'target', 'store_ids' => [$storeId]]);

        $first = $this->locs($this->generateFor($storeId, '_1'));
        $this->assertSame([], $this->locsOf($first, $path), 'First generation: the URL is left out.');

        $this->setRedirectsEnabled('default', false);
        $second = $this->locs($this->generateFor($storeId, '_2'));

        $this->assertCount(1, $this->locsOf($second, $path), 'Second generation: the URL is listed.');
    }
}

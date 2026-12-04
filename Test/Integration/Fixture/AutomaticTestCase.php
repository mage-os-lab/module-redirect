<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

/**
 * Base for the automatic-redirect acceptance tests (PLAN-I §7 AC-21 to AC-28) that make no storefront
 * request: they change the catalogue and read the rules the module made, or ask the matcher.
 *
 * Every concrete class declares, in its own docblock (class-level annotations are not inherited):
 * `@magentoAppArea` (frontend, or adminhtml for the product import), `@magentoAppIsolation enabled`
 * and `@magentoDbIsolation disabled`, so core's URL-rewrite observers and the module's commit
 * callbacks run as for a merchant.
 */
abstract class AutomaticTestCase extends MatcherTestCase
{
    use BuildsCatalog;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteCatalog();
        parent::tearDown();
    }
}

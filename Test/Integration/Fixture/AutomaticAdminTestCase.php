<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

/**
 * Base for the automatic-redirect acceptance tests that act through the admin (PLAN-I §7 AC-25).
 *
 * Concrete classes declare `@magentoAppArea adminhtml`, `@magentoAppIsolation enabled` and
 * `@magentoDbIsolation disabled`. No `$uri` is set, so core's two ACL tests skip: the controller
 * under test is core's, not the module's.
 */
abstract class AutomaticAdminTestCase extends AdminTestCase
{
    use BuildsCatalog;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'ac25-' . uniqid() . '/';
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteCatalog();
        parent::tearDown();
    }
}

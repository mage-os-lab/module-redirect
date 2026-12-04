<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\Cache\Manager as CacheManager;
use Magento\TestFramework\TestCase\AbstractController;

/**
 * Base for the storefront acceptance tests: requests through the front controller, rules through the
 * repository.
 *
 * Every concrete test class declares, in its own docblock (class-level annotations are not
 * inherited): `@magentoAppArea frontend`, `@magentoAppIsolation enabled` and
 * `@magentoDbIsolation disabled`. Database isolation is off so that rules are committed and their
 * change events run, as they do for a merchant, and so that product URL rewrites are written; the
 * rules and pages a test makes are deleted in tearDown(), and core fixtures revert themselves.
 *
 * Paths live under a prefix unique to the test, so a rule left by a run that died cannot collide
 * with this one's.
 */
abstract class StorefrontTestCase extends AbstractController
{
    use CreatesCmsPages;
    use ManagesRules;
    use StorefrontRequests;

    /**
     * This test's path prefix, e.g. `ac01-6578c0a1b2c3d/`.
     *
     * @var string|null
     */
    protected ?string $prefix = null;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = $this->prefixFor(static::class);
        $this->cleanRuleCache();
        // A page cached by an earlier test would answer instead of the front controller.
        $this->_objectManager->get(CacheManager::class)->clean(['full_page']);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->deleteCmsPages();
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * A path prefix from the class's AC number and a unique part.
     *
     * @param string $class
     * @return string
     */
    protected function prefixFor(string $class): string
    {
        $short = substr($class, (int) strrpos($class, '\\') + 1);

        return strtolower(substr($short, 0, 4)) . '-' . uniqid() . '/';
    }
}

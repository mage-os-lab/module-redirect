<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Seo\Model\Config as SeoConfig;
use PHPUnit\Framework\TestCase;

/**
 * Base for the MageOS_Seo integration tests (PLAN-I §7 AC-31 to AC-35) that are not storefront
 * requests: rules through the repository, real sitemaps through Seo's generator, store views for
 * hreflang.
 *
 * Every concrete class declares, in its own docblock (class-level annotations are not inherited):
 * `@magentoAppArea adminhtml`, `@magentoAppIsolation enabled` and `@magentoDbIsolation disabled`,
 * so rules are committed and their change events run as for a merchant; tearDown() deletes what a
 * test made. Paths live under a prefix unique to the test.
 */
abstract class SeoTestCase extends TestCase
{
    use CreatesCmsPages;
    use EntityUrls;
    use GeneratesSeoSitemaps;
    use ManagesRules;

    protected const GERMAN_HOST = 'http://de.localhost/';
    protected const FRENCH_HOST = 'http://fr.localhost/';

    /**
     * This test's path prefix, e.g. `ac31-6578c0a1b2c3d/`.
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
        $short        = substr(static::class, (int) strrpos(static::class, '\\') + 1);
        $this->prefix = strtolower(substr($short, 0, 4)) . '-' . uniqid() . '/';
        $this->setUpSitemaps();
        $this->cleanRuleCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->deleteCmsPages();
        $this->removeGeneratedSitemaps();
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * The ID of a store view made by a store data fixture.
     *
     * @param string $fixture
     * @return int
     */
    protected function storeIdOf(string $fixture): int
    {
        return (int) DataFixtureStorageManager::getStorage()->get($fixture)->getId();
    }

    /**
     * The code of a store view made by a store data fixture.
     *
     * @param string $fixture
     * @return string
     */
    protected function storeCodeOf(string $fixture): string
    {
        return (string) DataFixtureStorageManager::getStorage()->get($fixture)->getCode();
    }

    /**
     * Give a fixture store view an hreflang language and a host of its own.
     *
     * @param string $fixture
     * @param string $code
     * @param string $host
     * @return void
     */
    protected function inLanguage(string $fixture, string $code, string $host): void
    {
        $config    = Bootstrap::getObjectManager()->get(MutableScopeConfigInterface::class);
        $storeCode = $this->storeCodeOf($fixture);

        $config->setValue(SeoConfig::XML_HREFLANG_CODES, $code, 'store', $storeCode);
        $config->setValue('web/unsecure/base_url', $host, 'store', $storeCode);
        $config->setValue('web/unsecure/base_link_url', $host, 'store', $storeCode);
    }

    /**
     * The default store view in en-US, `german` in de-DE and `french` in fr-FR, each on its own host.
     *
     * Three store views, because a set of one is never declared: with two, a rule that removed the
     * other store view would leave nothing to compare.
     *
     * @return void
     */
    protected function threeLanguages(): void
    {
        $this->inLanguage('german', 'de-DE', self::GERMAN_HOST);
        $this->inLanguage('french', 'fr-FR', self::FRENCH_HOST);
    }

    /**
     * Assert that an alternate is the entity's URL in a fixture store view, on that store view's host.
     *
     * @param string $entityType UrlRewrite entity type: product, category or cms-page
     * @param int $entityId
     * @param string $fixture `german` or `french`
     * @param string $url
     * @param string $message
     * @return void
     */
    protected function assertAlternateOn(
        string $entityType,
        int $entityId,
        string $fixture,
        string $url,
        string $message = ''
    ): void {
        $host = $fixture === 'german' ? self::GERMAN_HOST : self::FRENCH_HOST;
        $path = $this->entityPath($entityType, $entityId, $this->storeIdOf($fixture));
        $this->assertUrlOn($host, $path, $url, $message);
    }

    /**
     * Set a store view's switch for the module.
     *
     * @param string $storeCode
     * @param bool $enabled
     * @return void
     */
    protected function setRedirectsEnabled(string $storeCode, bool $enabled): void
    {
        $this->setStoreConfig('mageos_redirect/general/enabled', $enabled ? '1' : '0', $storeCode);
    }
}

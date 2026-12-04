<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration;

use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Redirect\Model\Seo\Sitemap\Enricher;
use MageOS\Redirect\Model\Seo\Sitemap\Filter;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;
use MageOS\Seo\Model\Sitemap\Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The frozen plugin list (PLAN-I §6.3) is what the merged configuration holds: each plugin on its
 * method, with the hook type the builders were given.
 *
 * @magentoAppArea frontend
 */
class PluginWiringTest extends TestCase
{
    /**
     * @dataProvider plugins
     * @param string $type
     * @param string $method
     * @param string $plugin
     * @param int[] $hooks DefinitionInterface::LISTENER_* the plugin uses on the method
     * @return void
     */
    #[DataProvider('plugins')]
    public function testPluginIsOnItsMethod(string $type, string $method, string $plugin, array $hooks): void
    {
        $chain = $this->chain($type, $method);

        foreach ($hooks as $hook) {
            $this->assertContains($plugin, $chain[$hook], $type . '::' . $method);
        }
    }

    /**
     * Every plugin code on a method, by hook type, across the whole chain.
     *
     * getNext() answers one step at a time: the befores up to the first around plugin, that around
     * plugin, and the afters once no around is left. A before or after placed behind another
     * module's around plugin is only listed further along, so the chain is walked to its end.
     *
     * @param string $type
     * @param string $method
     * @return array<int, string[]> DefinitionInterface::LISTENER_* => plugin codes
     */
    private function chain(string $type, string $method): array
    {
        $pluginList = Bootstrap::getObjectManager()->get(PluginListInterface::class);
        $befores    = [];
        $afters     = [];
        $arounds    = [];
        $code       = '__self';
        do {
            $next      = (array) $pluginList->getNext($type, $method, $code);
            $befores[] = (array) ($next[DefinitionInterface::LISTENER_BEFORE] ?? []);
            $afters[]  = (array) ($next[DefinitionInterface::LISTENER_AFTER] ?? []);
            $code      = $next[DefinitionInterface::LISTENER_AROUND] ?? null;
            if ($code !== null) {
                $arounds[] = (string) $code;
            }
        } while ($code !== null && \count($arounds) < 100);

        return [
            DefinitionInterface::LISTENER_BEFORE => array_merge([], ...$befores),
            DefinitionInterface::LISTENER_AROUND => $arounds,
            DefinitionInterface::LISTENER_AFTER  => array_merge([], ...$afters),
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: int[]}>
     */
    public static function plugins(): array
    {
        $beforeAfter = [DefinitionInterface::LISTENER_BEFORE, DefinitionInterface::LISTENER_AFTER];
        $after       = [DefinitionInterface::LISTENER_AFTER];
        $deleted     = 'mageos_redirect_capture_deleted_product_urls';
        $massUpdate  = 'mageos_redirect_capture_mass_update_urls';
        $hreflang    = 'mageos_redirect_drop_redirected_alternates';

        return [
            'product delete'       => [ProductResource::class, 'delete', $deleted, $beforeAfter],
            'mass attributes'      => [Action::class, 'updateAttributes', $massUpdate, $beforeAfter],
            'mass websites'        => [Action::class, 'updateWebsites', $massUpdate, $beforeAfter],
            'hreflang entity'      => [UrlRewriteFetcher::class, 'fetchForEntity', $hreflang, $after],
            'hreflang CMS group'   => [UrlRewriteFetcher::class, 'fetchForCmsGroup', $hreflang, $after],
            'hreflang entities'    => [UrlRewriteFetcher::class, 'fetchForEntities', $hreflang, $after],
            'hreflang CMS groups'  => [UrlRewriteFetcher::class, 'fetchForCmsGroups', $hreflang, $after],
        ];
    }

    /**
     * Seo's sitemap generator is given this module's enricher and filter.
     *
     * @return void
     */
    public function testSeosSitemapGeneratorHasTheEnricherAndFilter(): void
    {
        $generator = Bootstrap::getObjectManager()->create(Generator::class);

        $this->assertNotEmpty(array_filter(
            $this->property($generator, 'enrichers'),
            static fn (object $enricher): bool => $enricher instanceof Enricher
        ));
        $this->assertNotEmpty(array_filter(
            $this->property($generator, 'filters'),
            static fn (object $filter): bool => $filter instanceof Filter
        ));
    }

    /**
     * Read a private array property of the generator; it has no getter for its collaborators.
     *
     * @param object $object
     * @param string $name
     * @return object[]
     */
    private function property(object $object, string $name): array
    {
        $reflection = new \ReflectionClass($object);
        while (!$reflection->hasProperty($name) && $reflection->getParentClass() !== false) {
            $reflection = $reflection->getParentClass();
        }

        return (array) $reflection->getProperty($name)->getValue($object);
    }
}

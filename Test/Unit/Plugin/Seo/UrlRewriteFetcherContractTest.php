<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Plugin\Seo;

use MageOS\Redirect\Plugin\Seo\UrlRewriteFetcherPlugin;
use MageOS\Seo\Model\Hreflang\UrlRewriteFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Tripwire (PLAN-I §6.10, AC-36): UrlRewriteFetcher is not part of MageOS_Seo's API, so a release
 * may rename or add a public method that returns hreflang paths. Without this, the plugin would
 * silently stop filtering. If it fails, read the new method and extend the plugin; do not delete
 * the test to turn CI green.
 */
class UrlRewriteFetcherContractTest extends TestCase
{
    private const PLUGGED = ['fetchForCmsGroup', 'fetchForCmsGroups', 'fetchForEntities', 'fetchForEntity'];

    public function testTheFetcherHasExactlyTheFourPluggedPublicMethods(): void
    {
        $methods = $this->publicMethods(UrlRewriteFetcher::class);

        $this->assertSame(
            self::PLUGGED,
            $methods,
            "Seo's UrlRewriteFetcher changed: review Plugin/Seo/UrlRewriteFetcherPlugin"
        );
    }

    public function testThePluginHasAnAfterMethodForEachOfThem(): void
    {
        $after = [];
        foreach ($this->publicMethods(UrlRewriteFetcherPlugin::class) as $name) {
            if (str_starts_with($name, 'after')) {
                $after[] = lcfirst(substr($name, \strlen('after')));
            }
        }

        $this->assertSame(
            self::PLUGGED,
            $after,
            "Seo's UrlRewriteFetcher changed: review Plugin/Seo/UrlRewriteFetcherPlugin"
        );
    }

    /**
     * A class's public method names, constructor aside, sorted.
     *
     * @param class-string $class
     * @return string[]
     */
    private function publicMethods(string $class): array
    {
        $names = [];
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isConstructor()) {
                $names[] = $method->getName();
            }
        }
        sort($names);

        return $names;
    }
}

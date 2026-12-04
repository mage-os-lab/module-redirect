<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\Log\Throttle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A stored value the module doesn't know (an old option, a typo through config:set) must read as
 * the documented default, never as something the code then has to guard against.
 */
class ConfigTest extends TestCase
{
    public function testFlagsAreReadPerStoreView(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->expects($this->once())
            ->method('isSetFlag')
            ->with(Config::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, 4)
            ->willReturn(true);

        $this->assertTrue((new Config($scopeConfig, $this->createStub(Throttle::class)))->isEnabled(4));
    }

    /**
     * @dataProvider flagMethods
     * @param string $method
     * @param string $path
     */
    #[DataProvider('flagMethods')]
    public function testEachFlagReadsItsOwnPath(string $method, string $path): void
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $asked): bool => $asked === $path
        );

        $this->assertTrue((new Config($scopeConfig, $this->createStub(Throttle::class)))->{$method}(1));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function flagMethods(): array
    {
        return [
            'enabled'           => ['isEnabled', Config::XML_PATH_ENABLED],
            'case sensitive'    => ['isCaseSensitive', Config::XML_PATH_CASE_SENSITIVE],
            'keep query'        => ['isQueryKept', Config::XML_PATH_KEEP_QUERY],
            'count hits'        => ['isHitCountingEnabled', Config::XML_PATH_COUNT_HITS],
            'disabled products' => ['isDisabledProductRedirectEnabled', Config::XML_PATH_AUTOMATIC_DISABLED],
            'removed products'  => ['isRemovedProductRedirectEnabled', Config::XML_PATH_AUTOMATIC_REMOVED],
        ];
    }

    /**
     * @dataProvider redirectTypes
     * @param mixed $stored
     * @param int $expected
     */
    #[DataProvider('redirectTypes')]
    public function testAutomaticRedirectType(mixed $stored, ?int $expected): void
    {
        $this->assertSame($expected, $this->config(Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE, $stored)
            ->getAutomaticRedirectType(1));
    }

    /**
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function redirectTypes(): array
    {
        return [
            'moved permanently'     => ['301', 301],
            'found'                 => ['302', 302],
            'temporary redirect'    => ['307', 307],
            'permanent redirect'    => ['308', 308],
            'gone, hand-written'    => ['410', 410],
            'unknown'               => ['999', null],
            'not a code we answer'  => ['303', null],
            'zero'                  => ['0', null],
            'text'                  => ['abc', null],
            'digits then text'      => ['301abc', null],
            'unset'                 => [null, 301],
            'empty'                 => ['', 301],
        ];
    }

    /**
     * @dataProvider fallbacks
     * @param mixed $stored
     * @param string $expected
     */
    #[DataProvider('fallbacks')]
    public function testFallback(mixed $stored, string $expected): void
    {
        $this->assertSame($expected, $this->config(Config::XML_PATH_AUTOMATIC_FALLBACK, $stored)->getFallback(1));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function fallbacks(): array
    {
        return [
            'home page'  => ['home', Config::FALLBACK_HOME],
            'gone'       => ['410', Config::FALLBACK_GONE],
            'not found'  => ['404', Config::FALLBACK_NOT_FOUND],
            'custom URL' => ['url', Config::FALLBACK_URL],
            'unknown'    => ['category', Config::FALLBACK_HOME],
            'unset'      => [null, Config::FALLBACK_HOME],
        ];
    }

    public function testFallbackUrlIsTrimmed(): void
    {
        $this->assertSame(
            'sale.html',
            $this->config(Config::XML_PATH_AUTOMATIC_FALLBACK_URL, "  sale.html \n")->getFallbackUrl(1)
        );
    }

    /**
     * @dataProvider lifetimes
     * @param mixed $stored
     * @param int|null $expected
     */
    #[DataProvider('lifetimes')]
    public function testAutomaticLifetimeDays(mixed $stored, ?int $expected): void
    {
        $this->assertSame(
            $expected,
            $this->config(Config::XML_PATH_AUTOMATIC_LIFETIME_DAYS, $stored)->getAutomaticLifetimeDays(1)
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function lifetimes(): array
    {
        return [
            'a year'   => ['365', 365],
            'one day'  => ['1', 1],
            'zero'     => ['0', null],
            'negative' => ['-5', null],
            'empty'    => ['', null],
            'unset'    => [null, null],
        ];
    }

    /**
     * A Config whose store-view value for one path is $stored.
     *
     * @param string $path
     * @param mixed $stored
     * @param Throttle|null $throttle
     * @return Config
     */
    private function config(string $path, mixed $stored, ?Throttle $throttle = null): Config
    {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $asked, string $scope, int $storeId): mixed
                => $asked === $path && $scope === ScopeInterface::SCOPE_STORE && $storeId === 1 ? $stored : null
        );

        return new Config($scopeConfig, $throttle ?? $this->createStub(Throttle::class));
    }

    public function testAnInvalidRedirectTypeLogsOnceThroughTheThrottleAndIsIgnored(): void
    {
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'config_' . Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE,
            $this->logicalNot($this->stringContains('999')),
            $this->callback(static fn (array $context): bool => $context['path']
                    === Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE
                && $context['store_id'] === 1
                && $context['value'] === '999')
        );

        $this->assertNull(
            $this->config(Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE, '999', $throttle)->getAutomaticRedirectType(1)
        );
    }

    public function testAnUnknownFallbackLogsThroughTheThrottleAndStillAnswersHome(): void
    {
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->once())->method('warning')->with(
            'config_' . Config::XML_PATH_AUTOMATIC_FALLBACK,
            $this->anything(),
            $this->callback(static fn (array $context): bool => $context['value'] === 'sideways'
                && $context['store_id'] === 1)
        );

        $this->assertSame(
            Config::FALLBACK_HOME,
            $this->config(Config::XML_PATH_AUTOMATIC_FALLBACK, 'sideways', $throttle)->getFallback(1)
        );
    }

    public function testKnownAndUnsetValuesLogNothing(): void
    {
        $throttle = $this->createMock(Throttle::class);
        $throttle->expects($this->never())->method('warning');

        $this->assertSame(
            302,
            $this->config(Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE, '302', $throttle)->getAutomaticRedirectType(1)
        );
        $this->assertSame(
            Config::FALLBACK_GONE,
            $this->config(Config::XML_PATH_AUTOMATIC_FALLBACK, '410', $throttle)->getFallback(1)
        );
        $this->assertSame(
            410,
            $this->config(Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE, '410', $throttle)->getAutomaticRedirectType(1)
        );
        $this->config(Config::XML_PATH_AUTOMATIC_REDIRECT_TYPE, null, $throttle)->getAutomaticRedirectType(1);
        $this->config(Config::XML_PATH_AUTOMATIC_FALLBACK, null, $throttle)->getFallback(1);
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Target;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Model\Target\SafeLocation;
use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The open-redirect guard (PLAN-I §6.4 step 7, AC-11): every vector either stays on the store's
 * own host or is refused.
 */
class SafeLocationTest extends TestCase
{
    /**
     * Relative locations, however they are written, end up on the store's host.
     *
     * @dataProvider relativeLocations
     * @param string $location
     * @param string $expected
     */
    #[DataProvider('relativeLocations')]
    public function testRelativeLocationsStayOnTheStoresHost(string $location, string $expected): void
    {
        $this->assertSame($expected, $this->guard()->secure($location, 1, $location));
        $this->assertSame($expected, $this->guard()->secure($location, 1), 'An entity path is guarded alike.');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function relativeLocations(): array
    {
        return [
            'path'                     => ['new-page', 'https://shop.test/new-page'],
            'leading slash'            => ['/new-page', 'https://shop.test/new-page'],
            'home page'                => ['/', 'https://shop.test/'],
            'empty'                    => ['', 'https://shop.test/'],
            'query only'               => ['?a=1', 'https://shop.test/?a=1'],
            'scheme-relative //host'   => ['//evil.example/x', 'https://shop.test/evil.example/x'],
            'slash backslash host'     => ['/\\evil.example', 'https://shop.test/evil.example'],
            'two backslashes'          => ['\\\\evil.example', 'https://shop.test/evil.example'],
            'encoded //host'           => ['%2F%2Fevil.example', 'https://shop.test/%2F%2Fevil.example'],
            'encoded backslash'        => ['%5Cevil.example', 'https://shop.test/%5Cevil.example'],
            'surrounding spaces'       => [' //evil.example ', 'https://shop.test/evil.example'],
            'inner backslash kept'     => ['a\\b', 'https://shop.test/a\\b'],
            'colon after the first /'  => ['./sale:summer', 'https://shop.test/./sale:summer'],
        ];
    }

    /**
     * @dataProvider refusedLocations
     * @param string $location
     * @param string|null $writtenTarget
     */
    #[DataProvider('refusedLocations')]
    public function testDangerousLocationsAreRefused(string $location, ?string $writtenTarget): void
    {
        $this->assertNull($this->guard()->secure($location, 1, $writtenTarget));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function refusedLocations(): array
    {
        return [
            'CR LF header split'           => ["new\r\nSet-Cookie: a=b", "new\r\nSet-Cookie: a=b"],
            'LF alone'                     => ["new\nx", 'new'],
            'NUL'                          => ["new\x00", 'new'],
            'tab'                          => ["\tnew", 'new'],
            'unit separator'               => ["new\x1F", 'new'],
            'DEL'                          => ["new\x7F", 'new'],
            'control in an absolute URL'   => ["https://shop.test/a\r\nb", 'https://shop.test/$1'],
            'javascript:'                  => ['javascript:alert(1)', 'javascript:alert(1)'],
            'JavaScript: mixed case'       => ['JavaScript:alert(1)', 'JavaScript:alert(1)'],
            'javascript: after spaces'     => [' javascript:alert(1)', ' javascript:alert(1)'],
            'javascript: as an entity'     => ['javascript:alert(1)', null],
            'data:'                        => ['data:text/html,x', 'data:text/html,x'],
            'vbscript:'                    => ['vbscript:x', 'vbscript:x'],
            'mailto:'                      => ['mailto:a@example.com', 'mailto:a@example.com'],
            'first segment with a colon'   => ['sale:summer', 'sale:summer'],
            'https: without slashes'       => ['https:evil.example', 'https:evil.example'],
            'http: with backslashes'       => ['http:\\\\evil.example', 'http:\\\\evil.example'],
            'https:/\\'                    => ['https:/\\evil.example', 'https:/\\evil.example'],
            'no host'                      => ['https:///path', 'https:///path'],
            'user name'                    => ['https://user@shop.test/', 'https://user@shop.test/'],
            'user and password'            => ['https://u:p@shop.test/', 'https://u:p@shop.test/'],
            'backslash in the authority'   => ['https://shop.test\\@evil.example/', 'https://shop.test\\@x/'],
            'host changed by a capture'    => ['https://evil.example/x', 'https://example.com/$1'],
            'capture glued to the host'    => ['https://example.com%40evil.example', 'https://example.com$1'],
            'port changed'                 => ['https://example.com:8443/a', 'https://example.com/a'],
            'scheme changed'               => ['http://example.com/a', 'https://example.com/a'],
            'relative turned absolute'     => ['https://evil.example/', 'new/$1'],
        ];
    }

    /**
     * @dataProvider absoluteLocations
     * @param string $location
     * @param string|null $writtenTarget
     */
    #[DataProvider('absoluteLocations')]
    public function testAbsoluteLocationsOnTheWrittenHostAreKept(string $location, ?string $writtenTarget): void
    {
        $this->assertSame($location, $this->guard()->secure($location, 1, $writtenTarget));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function absoluteLocations(): array
    {
        return [
            'another host, as written'  => ['https://other.example/new', 'https://other.example/new'],
            'with a capture in the path' => ['https://other.example/a%20b', 'https://other.example/$1'],
            'http'                      => ['http://other.example/a', 'http://other.example/a'],
            'host case differs'         => ['https://example.COM/a', 'HTTPS://Example.com/$1'],
            'port kept'                 => ['https://example.com:8443/a', 'https://example.com:8443/$1'],
            'query and fragment'        => ['https://example.com?a=1#x', 'https://example.com?a=1#x'],
            'not written by the rule'   => ['https://shop.test/a', null],
            'written with a space before it' => ['https://other.example/a', ' https://other.example/a'],
        ];
    }

    public function testTheBaseUrlIsTheStoreViewsConfiguredScheme(): void
    {
        $guard = $this->guard(secure: false);

        $this->assertSame('http://shop.test/new', $guard->secure('new', 1, 'new'));
    }

    public function testTheBaseUrlIsTheStoreViewsOwn(): void
    {
        $store = $this->store('https://shop.test/en/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->expects($this->once())->method('getStore')->with(4)->willReturn($store);

        $this->assertSame(
            'https://shop.test/en/new',
            (new SafeLocation($storeManager, new UrlParts()))->secure('/new', 4, '/new')
        );
    }

    public function testAStoreWithoutUrlsIsAProgrammingError(): void
    {
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->createStub(StoreInterface::class));

        $this->expectException(\LogicException::class);

        (new SafeLocation($storeManager, new UrlParts()))->secure('new', 1, 'new');
    }

    public function testHasControlCharacters(): void
    {
        $guard = $this->guard();

        $this->assertTrue($guard->hasControlCharacters("a\rb"));
        $this->assertTrue($guard->hasControlCharacters("\x7F"));
        $this->assertFalse($guard->hasControlCharacters('a%0D%0Ab é'));
    }

    /**
     * The guard for a store whose base link URL is https://shop.test/ (or http://, not secure).
     *
     * @param bool $secure Whether the store view uses secure URLs on the storefront
     * @return SafeLocation
     */
    private function guard(bool $secure = true): SafeLocation
    {
        $store = $this->store('https://shop.test/', 'http://shop.test/', $secure);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new SafeLocation($storeManager, new UrlParts());
    }

    /**
     * A store view stub with the given base link URLs.
     *
     * @param string $secureBase
     * @param string|null $unsecureBase
     * @param bool $secure
     * @return Store
     */
    private function store(string $secureBase, ?string $unsecureBase = null, bool $secure = true): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('isUrlSecure')->willReturn($secure);
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type = 'link', ?bool $isSecure = null): string
                => $type === 'link' && $isSecure === false ? ($unsecureBase ?? $secureBase) : $secureBase
        );

        return $store;
    }
}

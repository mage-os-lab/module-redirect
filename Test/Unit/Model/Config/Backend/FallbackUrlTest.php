<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Config\Backend;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use MageOS\Redirect\Model\Config\Backend\FallbackUrl;
use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `automatic/fallback_url` accepts an absolute http(s) URL or a store-relative path (PLAN-I §6.8).
 */
class FallbackUrlTest extends TestCase
{
    /**
     * @dataProvider acceptedValues
     * @param string $value
     * @param string $stored
     */
    #[DataProvider('acceptedValues')]
    public function testAUsableValueIsStoredTrimmed(string $value, string $stored): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        $backend->beforeSave();

        $this->assertSame($stored, $backend->getValue());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedValues(): array
    {
        return [
            'empty'                    => ['', ''],
            'spaces only'              => ['   ', ''],
            'a path'                   => ['sale', 'sale'],
            'a nested path with query' => ['sale/winter.html?x=1', 'sale/winter.html?x=1'],
            'a root path'              => ['/', '/'],
            'https'                    => ['https://example.com/sale', 'https://example.com/sale'],
            'http with a port'         => [' http://example.com:8080/x ', 'http://example.com:8080/x'],
            'an upper-case scheme'     => ['HTTPS://example.com', 'HTTPS://example.com'],
        ];
    }

    /**
     * @dataProvider refusedValues
     * @param string $value
     * @param string $says
     */
    #[DataProvider('refusedValues')]
    public function testAnUnusableValueIsRefusedBeforeItIsSaved(string $value, string $says): void
    {
        $backend = $this->backend();
        $backend->setValue($value);

        try {
            $backend->beforeSave();
            $this->fail('The value should have been refused.');
        } catch (LocalizedException $exception) {
            $this->assertStringContainsString($says, $exception->getMessage());
            $this->assertStringStartsWith('Custom URL: ', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedValues(): array
    {
        return [
            'a line break'            => ["sale\nSet-Cookie: x=1", 'control character'],
            'a tab in an address'     => ["https://example.com/\tx", 'control character'],
            'a NEL'                   => ["sale\u{0085}", 'control character'],
            'javascript'              => ['javascript:alert(1)', 'only http and https'],
            'mailto'                  => ['mailto:a@example.com', 'only http and https'],
            'ftp'                     => ['ftp://example.com/x', 'only http and https'],
            'protocol-relative'       => ['//evil.example/x', 'path on this store'],
            'a backslash path'        => ['\\evil.example', 'path on this store'],
            'a backslash later'       => ['sale\\x', 'path on this store'],
            'no host'                 => ['https:///x', 'needs a host'],
            'credentials in the host' => ['https://user:pass@example.com/', 'needs a host'],
            'a backslash in the host' => ['https://example.com\\@evil.example/', 'needs a host'],
        ];
    }

    public function testEmptyHasNoProblem(): void
    {
        $this->assertNull($this->backend()->problemWith(''));
    }

    /**
     * @return FallbackUrl
     */
    private function backend(): FallbackUrl
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));

        return new FallbackUrl(
            $context,
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            new UrlParts()
        );
    }
}

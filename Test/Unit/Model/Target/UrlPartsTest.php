<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Target;

use MageOS\Redirect\Model\Target\UrlParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a target's scheme and host are, shared by the validator at save and the guard at runtime.
 */
class UrlPartsTest extends TestCase
{
    /**
     * @dataProvider authorities
     * @param string $url
     * @param string|null $authority
     */
    #[DataProvider('authorities')]
    public function testAuthorityIsTheLowerCasedSchemeAndHostWithPort(string $url, ?string $authority): void
    {
        $this->assertSame($authority, (new UrlParts())->authority($url));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function authorities(): array
    {
        return [
            'plain'                   => ['https://shop.test/x', 'https://shop.test'],
            'case folded'             => ['HTTPS://Shop.Test/x?y=1', 'https://shop.test'],
            'with a port'             => ['http://Shop.Test:8080#top', 'http://shop.test:8080'],
            'a user name'             => ['https://user@shop.test/', null],
            'a backslash'             => ['https://shop.test\\@evil.example/', null],
            'not http'                => ['ftp://shop.test/', null],
            'a relative path'         => ['shop.test/x', null],
            'no host'                 => ['https:///x', null],
        ];
    }

    public function testSchemeIsReadAsWrittenAndRelativePathsHaveNone(): void
    {
        $parts = new UrlParts();

        $this->assertSame('HTTPS', $parts->scheme('HTTPS://a.test'));
        $this->assertSame('mailto', $parts->scheme('mailto:a@b.test'));
        $this->assertNull($parts->scheme('a/b:c'));
    }
}

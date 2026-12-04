<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Redirect;

use MageOS\Redirect\Model\Redirect\PathNormaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A rule is stored in one form however it was typed, and a request is looked up in forms that can
 * equal it character for character (PLAN-I §6.4 step 3, §6.13).
 */
class PathNormaliserTest extends TestCase
{
    /**
     * @dataProvider storedForms
     * @param string $entered
     * @param string $stored
     */
    #[DataProvider('storedForms')]
    public function testNormalise(string $entered, string $stored): void
    {
        $this->assertSame($stored, (new PathNormaliser())->normalise($entered));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function storedForms(): array
    {
        return [
            'plain'                       => ['old-page', 'old-page'],
            'slashes around'              => ['/old/page/', 'old/page'],
            'repeated slashes around'     => ['//old//', 'old'],
            'whitespace and slashes'      => [" \t/ old /\n", 'old'],
            'inner whitespace kept'       => ['old page', 'old page'],
            'case kept'                   => ['Old-Page', 'Old-Page'],
            'double star collapsed'       => ['blog/**/post', 'blog/*/post'],
            'triple star collapsed'       => ['blog/***', 'blog/*'],
            'single star kept'            => ['blog/*', 'blog/*'],
            'query sorted'                => ['old?b=2&a=1', 'old?a=1&b=2'],
            'slash before query dropped'  => ['old/?a=1', 'old?a=1'],
            'empty query dropped'         => ['old?', 'old'],
            'empty parameters dropped'    => ['old?&&b=2&&a=1&', 'old?a=1&b=2'],
            'star in query collapsed'     => ['old?x=**', 'old?x=*'],
            'repeated names in order'     => ['old?a=2&a=1', 'old?a=1&a=2'],
            'only a query'                => ['/?utm=1', '?utm=1'],
            'empty'                       => ['', ''],
            'only a slash'                => ['/', ''],
            'encoded kept as written'     => ['caf%C3%A9', 'caf%C3%A9'],
            'a ? inside the query kept'   => ['old?a=1?b=2', 'old?a=1?b=2'],
        ];
    }

    public function testIsWildcard(): void
    {
        $normaliser = new PathNormaliser();

        $this->assertTrue($normaliser->isWildcard('blog/*'));
        $this->assertTrue($normaliser->isWildcard('old?x=*'));
        $this->assertFalse($normaliser->isWildcard('blog/post'));
    }

    /**
     * @dataProvider literalPrefixes
     * @param string $normalised
     * @param string $prefix
     */
    #[DataProvider('literalPrefixes')]
    public function testLiteralPrefix(string $normalised, string $prefix): void
    {
        $this->assertSame($prefix, (new PathNormaliser())->literalPrefix($normalised));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function literalPrefixes(): array
    {
        return [
            'pattern'           => ['blog/*', 'blog/'],
            'two stars'         => ['blog/*/post-*', 'blog/'],
            'leading star'      => ['*.html', ''],
            'no star'           => ['old-page', 'old-page'],
            'star in the query' => ['old?x=*', 'old?x='],
        ];
    }

    /**
     * @dataProvider requests
     * @param string $path
     * @param string $query
     * @param string[] $candidates
     */
    #[DataProvider('requests')]
    public function testRequestCandidates(string $path, string $query, array $candidates): void
    {
        $this->assertSame($candidates, (new PathNormaliser())->requestCandidates($path, $query));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string[]}>
     */
    public static function requests(): array
    {
        return [
            'plain path'           => ['old', '', ['old']],
            'slashes trimmed'      => ['/old/', '', ['old']],
            'encoded and decoded'  => ['caf%C3%A9', '', ['caf%C3%A9', 'café']],
            'encoded slash'        => ['%2Fold', '', ['%2Fold', 'old']],
            'plus is not a space'  => ['a+b', '', ['a+b']],
            'with a query, sorted' => ['old', 'b=2&a=1', ['old', 'old?a=1&b=2']],
            'both with a query'    => ['a%20b', 'x=1', ['a%20b', 'a b', 'a%20b?x=1', 'a b?x=1']],
            'empty query'          => ['old', '&&', ['old']],
            'home page'            => ['', '', ['']],
        ];
    }

    public function testDecodedPath(): void
    {
        $normaliser = new PathNormaliser();

        $this->assertSame('a/b', $normaliser->decodedPath('a%2Fb/'));
        $this->assertSame('a+b', $normaliser->decodedPath('a+b'));
        $this->assertSame('old', $normaliser->decodedPath('%2F%2Fold'));
    }

    public function testSortQuery(): void
    {
        $normaliser = new PathNormaliser();

        $this->assertSame('a=1&b=2', $normaliser->sortQuery('b=2&a=1'));
        $this->assertSame('a=1&b=2', $normaliser->sortQuery(' b=2&a=1 '));
        $this->assertSame('', $normaliser->sortQuery(''));
        $this->assertSame('a=%20', $normaliser->sortQuery('&a=%20&'));
    }
}

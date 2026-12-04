<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model\Target;

use MageOS\Redirect\Model\Target\QueryMerger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The request's query string follows the redirect, the target's own parameters win, and nothing
 * from the request reaches the Location header unencoded (PLAN-I §6.4 step 8, AC-8).
 */
class QueryMergerTest extends TestCase
{
    /**
     * @dataProvider merges
     * @param string $location
     * @param string $requestQuery
     * @param string $expected
     */
    #[DataProvider('merges')]
    public function testMerge(string $location, string $requestQuery, string $expected): void
    {
        $this->assertSame($expected, (new QueryMerger())->merge($location, $requestQuery));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function merges(): array
    {
        $new = 'https://shop.test/new';

        return [
            'no request query'             => [$new, '', $new],
            'request query added'          => [$new, 'utm_source=mail', $new . '?utm_source=mail'],
            'after the target\'s own'      => [$new . '?a=1', 'b=2', $new . '?a=1&b=2'],
            'the target wins a conflict'   => [$new . '?a=1', 'a=2&b=3', $new . '?a=1&b=3'],
            'names compared decoded'       => [$new . '?a%5B%5D=1', 'a[]=2&c=3', $new . '?a%5B%5D=1&c=3'],
            'repeated request names kept'  => [$new, 'a[]=1&a[]=2', $new . '?a%5B%5D=1&a%5B%5D=2'],
            'before the fragment'          => [$new . '#top', 'x=1', $new . '?x=1#top'],
            'fragment with a query'        => [$new . '?a=1#top', 'x=1', $new . '?a=1&x=1#top'],
            'empty parameters dropped'     => [$new, '&&a=1&', $new . '?a=1'],
            'a leading ? ignored'          => [$new, '?a=1', $new . '?a=1'],
            'empty target query'           => [$new . '?', 'a=1', $new . '?a=1'],
            'empty target query, nothing'  => [$new . '?', '', $new . '?'],
            'only empty parameters'        => [$new . '?', '&&', $new . '?'],
            'the location kept as it is'   => [$new . '?b=2&a=1#x', '', $new . '?b=2&a=1#x'],
            'a flag without a value'       => [$new, 'debug', $new . '?debug'],
            'encoded values kept'          => [$new, 'q=a%20b', $new . '?q=a%20b'],
            'raw space encoded'            => [$new, 'q=a b', $new . '?q=a%20b'],
            'markup encoded'               => [$new, 'q=<script>"\'', $new . '?q=%3Cscript%3E%22\''],
            'CR LF encoded'                => [$new, "q=a\r\nSet-Cookie:x", $new . '?q=a%0D%0ASet-Cookie:x'],
            'non-ASCII encoded per byte'   => [$new, 'q=é', $new . '?q=%C3%A9'],
            'safe characters as they are'  => [$new, "q=a-._~!$'()*+,;:@/?", $new . "?q=a-._~!$'()*+,;:@/?"],
            'the target is never encoded'  => [$new . '?a=<b>', 'c=1', $new . '?a=<b>&c=1'],
            'a ? inside the target\'s query' => [$new . '?a=1?b=2', 'c=3', $new . '?a=1?b=2&c=3'],
        ];
    }
}

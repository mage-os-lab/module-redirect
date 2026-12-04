<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Router;

use MageOS\Redirect\Model\Matcher;
use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mark's "cap at 8 KiB" (R-security), through the storefront: a request whose path plus query is
 * longer than Matcher::MAX_REQUEST_LENGTH bytes is matched against no rule, and exactly the limit
 * still matches.
 *
 * The storefront passes its path info with its leading `/`, which doesn't count, so the storefront
 * meets the same limit as Test a URL and GraphQL's `route` (R-docs, Phase 5: it was one byte short
 * here). The length is of the path after the base URL's `/`, plus `?` and the query when there is
 * one. Two shapes: the length in the path (a wildcard rule) and in the query (an exact rule that
 * carries the query to the target). One request per test method.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class RequestLengthTest extends StorefrontTestCase
{
    /**
     * @dataProvider lengths
     * @param int $length
     * @param bool $matches
     * @return void
     */
    #[DataProvider('lengths')]
    public function testALongPathMatchesUpToTheLimitOnly(int $length, bool $matches): void
    {
        $this->rule(['request_path' => $this->prefix . 'big/*', 'target_path' => $this->prefix . 'new']);
        $head = $this->prefix . 'big/';
        $path = $head . str_repeat('a', $length - \strlen($head));
        $this->assertSame($length, \strlen($path), 'The fixture path has the intended length.');

        $response = $this->send($path);

        if ($matches) {
            $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new');
        } else {
            $this->assertNotRedirected($response, 404);
        }
    }

    /**
     * @dataProvider lengths
     * @param int $length
     * @param bool $matches
     * @return void
     */
    #[DataProvider('lengths')]
    public function testALongQueryMatchesUpToTheLimitOnly(int $length, bool $matches): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $head  = $this->prefix . 'old?q=';
        $value = str_repeat('a', $length - \strlen($head));
        $this->assertSame($length, \strlen($head . $value), 'The fixture URL has the intended length.');

        $response = $this->send($head . $value);

        if ($matches) {
            $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new?q=' . $value);
        } else {
            $this->assertNotRedirected($response, 404);
        }
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function lengths(): array
    {
        return [
            'exactly the limit' => [Matcher::MAX_REQUEST_LENGTH, true],
            'one byte over'     => [Matcher::MAX_REQUEST_LENGTH + 1, false],
        ];
    }
}

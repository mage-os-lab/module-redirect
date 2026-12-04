<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\Explain;
use MageOS\Redirect\Model\Matcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test a URL and `redirect:test` explain the matcher's own decision for both stages, from a full
 * URL or a path.
 */
class ExplainTest extends TestCase
{
    /**
     * @dataProvider inputs
     * @param string $input
     * @param string $path
     * @param string $query
     * @param bool $outside
     */
    #[DataProvider('inputs')]
    public function testTheInputIsSplitAsTheStorefrontWould(
        string $input,
        string $path,
        string $query,
        bool $outside
    ): void {
        $matcher = $this->createMock(Matcher::class);
        $asked   = [];
        $matcher->expects($this->exactly(2))->method('decide')->willReturnCallback(
            function (string $askedPath, string $askedQuery, int $storeId, string $stage) use (&$asked): array {
                $asked[] = [$askedPath, $askedQuery, $storeId, $stage];

                return $this->decision($stage);
            }
        );

        $explanation = (new Explain($matcher, $this->storeManager()))->explain($input, 2);

        $this->assertSame(
            [
                [$path, $query, 2, RedirectMatcherInterface::STAGE_ALWAYS],
                [$path, $query, 2, RedirectMatcherInterface::STAGE_NOT_FOUND],
            ],
            $asked
        );
        $this->assertSame(trim($input), $explanation['input']);
        $this->assertSame(2, $explanation['store_id']);
        $this->assertSame($path, $explanation['path']);
        $this->assertSame($query, $explanation['query']);
        $this->assertSame($outside, $explanation['outside_store']);
        $this->assertSame(RedirectMatcherInterface::STAGE_ALWAYS, $explanation['always']['stage']);
        $this->assertSame(RedirectMatcherInterface::STAGE_NOT_FOUND, $explanation['not_found']['stage']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function inputs(): array
    {
        return [
            'path'                          => ['old-page', 'old-page', '', false],
            'path with a slash and a query' => [' /old-page?b=2&a=1 ', 'old-page', 'b=2&a=1', false],
            'fragment dropped'              => ['old#top', 'old', '', false],
            'URL under the secure base'     => ['https://shop.test/en/old?x=1#top', 'old', 'x=1', false],
            'URL under the plain base'      => ['http://shop.test/en/old', 'old', '', false],
            'scheme and host in any case'   => ['HTTPS://Shop.Test/en/old', 'old', '', false],
            'the base itself'               => ['https://shop.test/en', '', '', false],
            'the base with a query'         => ['https://shop.test/en?x=1', '', 'x=1', false],
            'another store view\'s path'    => ['https://shop.test/english/old', 'english/old', '', true],
            'another host'                  => ['https://other.example/old?x=1', 'old', 'x=1', true],
            'another host, no path'         => ['https://other.example', '', '', true],
            'encoded path kept'             => ['https://shop.test/en/caf%C3%A9', 'caf%C3%A9', '', false],
            'a URL inside a path'           => ['go/https://evil.example/x', 'go/https://evil.example/x', '', false],
            'a ? inside the query'          => ['old?a=1?b=2', 'old', 'a=1?b=2', false],
        ];
    }

    public function testAStoreWithoutBaseUrlsMakesEveryFullUrlOutsideTheStore(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $matcher = $this->createStub(Matcher::class);
        $matcher->method('decide')->willReturnCallback(
            fn (string $path, string $query, int $storeId, string $stage): array => $this->decision($stage)
        );

        $explanation = (new Explain($matcher, $storeManager))->explain('https://shop.test/en/old', 2);

        $this->assertTrue($explanation['outside_store']);
        $this->assertSame('en/old', $explanation['path']);
    }

    public function testABaseUrlThatReadsAsNothingMakesAFullUrlOutsideTheStore(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn(null);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $matcher = $this->createStub(Matcher::class);
        $matcher->method('decide')->willReturnCallback(
            fn (string $path, string $query, int $storeId, string $stage): array => $this->decision($stage)
        );

        $explanation = (new Explain($matcher, $storeManager))->explain('https://shop.test/en/old', 2);

        $this->assertTrue($explanation['outside_store']);
    }

    /**
     * A decision as Matcher::decide() returns it, matching nothing.
     *
     * @param string $stage
     * @return array<string, mixed>
     */
    private function decision(string $stage): array
    {
        return [
            'stage'           => $stage,
            'store_id'        => 2,
            'path'            => '',
            'query'           => '',
            'status'          => Matcher::STATUS_NO_MATCH,
            'has_rules'       => false,
            'case_sensitive'  => false,
            'candidates'      => [],
            'considered'      => [],
            'automatic_asked' => false,
            'result'          => null,
        ];
    }

    /**
     * A store view whose base link URLs are https://shop.test/en/ and http://shop.test/en/.
     *
     * @return StoreManagerInterface
     */
    private function storeManager(): StoreManagerInterface
    {
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type = 'link', ?bool $secure = null): string
                => ($secure === false ? 'http' : 'https') . '://shop.test/en/'
        );
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return $storeManager;
    }
}

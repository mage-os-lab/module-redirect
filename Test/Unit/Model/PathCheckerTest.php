<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MageOS\Redirect\Model\Cache\Type\RedirectRules;
use MageOS\Redirect\Model\Config;
use MageOS\Redirect\Model\PathChecker;
use MageOS\Redirect\Model\Redirect\PathNormaliser;
use MageOS\Redirect\Model\Redirect\Pattern;
use MageOS\Redirect\Model\Redirect\PatternIndex;
use MageOS\Redirect\Model\ResourceModel\Redirect\Lookup;
use PHPUnit\Framework\TestCase;

/**
 * Which sitemap paths an always-apply rule redirects (PLAN-I §6.10): the matcher's own steps, one
 * lookup per call, nothing kept between calls.
 */
class PathCheckerTest extends TestCase
{
    public function testExactRulesRedirectTheirPathsInOneLookup(): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->method('hasExactRules')->willReturn(true);
        $lookup->method('findPatterns')->willReturn([]);
        $lookup->expects($this->once())->method('findExact')
            ->with(['old', 'live.html', 'Old-Two', 'caf%C3%A9', 'café'], 1, false)
            ->willReturn([$this->row('old'), $this->row('old-two'), $this->row('café')]);

        $redirected = $this->checker($lookup)->redirected(['old', 'live.html', 'Old-Two', 'caf%C3%A9'], 1);

        $this->assertSame(['old', 'Old-Two', 'caf%C3%A9'], $redirected);
    }

    public function testCaseSensitiveMatchingComparesByteForByte(): void
    {
        $lookup = $this->lookup(exact: [$this->row('old'), $this->row('old-two')]);

        $this->assertSame(['old'], $this->checker($lookup, caseSensitive: true)->redirected(['old', 'Old-Two'], 1));
    }

    public function testAQueryIsIgnoredSoQuerySpecificRulesNeverMatch(): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->method('hasExactRules')->willReturn(true);
        $lookup->method('findPatterns')->willReturn([]);
        $lookup->expects($this->once())->method('findExact')->with(['old'], 1, false)
            ->willReturn([$this->row('old')]);

        $this->assertSame(['old?x=1'], $this->checker($lookup)->redirected(['old?x=1'], 1));
    }

    public function testPatternsRedirectTheirPaths(): void
    {
        $lookup = $this->lookupMock([$this->row('blog/*', 1), $this->row('p?id=*', 2), $this->row('*.php', 3)]);
        $lookup->expects($this->never())->method('findExact');

        $redirected = $this->checker($lookup)->redirected(['blog/2020/post', 'blog', 'p', 'shop/index.php'], 1);

        $this->assertSame(['blog/2020/post', 'shop/index.php'], $redirected);
    }

    public function testAPatternMatchesTheDecodedPath(): void
    {
        $lookup = $this->lookup(patterns: [$this->row('café/*')]);

        $this->assertSame(['caf%C3%A9/x'], $this->checker($lookup)->redirected(['caf%C3%A9/x', 'cafe/x'], 1));
    }

    public function testDuplicatesAreReturnedOnceInTheOrderGiven(): void
    {
        $lookup = $this->lookup(exact: [$this->row('b'), $this->row('a')]);

        $this->assertSame(['b', 'a'], $this->checker($lookup)->redirected(['b', 'x', 'a', 'b'], 1));
    }

    public function testADuplicateBeforeOtherPathsKeepsEveryPathInItsPlace(): void
    {
        $lookup = $this->lookup(exact: [$this->row('b')]);

        $this->assertSame(['b'], $this->checker($lookup)->redirected(['b', 'b', 'c'], 1));
    }

    public function testExactRulesAreComparedFoldingNonAsciiCaseToo(): void
    {
        $lookup = $this->lookup(exact: [$this->row('école')]);

        $this->assertSame(['ÉCOLE'], $this->checker($lookup)->redirected(['ÉCOLE', 'other'], 1));
    }

    public function testOffItReadsNothing(): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->never())->method('findExact');
        $lookup->expects($this->never())->method('findPatterns');
        $lookup->expects($this->never())->method('hasExactRules');
        $cache = $this->createMock(RedirectRules::class);
        $cache->expects($this->never())->method('load');

        $this->assertSame([], $this->checker($lookup, enabled: false, cache: $cache)->redirected(['old'], 1));
    }

    public function testWithoutRulesItLooksNothingUp(): void
    {
        $lookup = $this->lookupMock();
        $lookup->expects($this->never())->method('findExact');

        $this->assertSame([], $this->checker($lookup)->redirected(['old'], 1));
    }

    public function testNoPathsReadNothing(): void
    {
        $cache = $this->createMock(RedirectRules::class);
        $cache->expects($this->never())->method('load');

        $this->assertSame([], $this->checker($this->lookup(), cache: $cache)->redirected([], 1));
    }

    public function testItAsksForTheAlwaysApplyRulesOfTheStoreView(): void
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->expects($this->once())->method('findPatterns')->with(3, false)->willReturn([]);
        $lookup->expects($this->once())->method('hasExactRules')->with(3, false)->willReturn(false);

        $this->checker($lookup)->redirected(['old'], 3);
    }

    public function testNothingIsKeptBetweenCalls(): void
    {
        $indexLoads = 0;
        $cache      = $this->createStub(RedirectRules::class);
        $cache->method('load')->willReturnCallback(
            static function (string $key) use (&$indexLoads): mixed {
                // The generation token is read beside the index on a miss; only the index is counted.
                $indexLoads += $key === RedirectRules::GENERATION_KEY ? 0 : 1;

                return false;
            }
        );
        $checker = $this->checker($this->lookup(), cache: $cache);

        $checker->redirected(['old'], 1);
        $checker->redirected(['old'], 1);

        $this->assertSame(2, $indexLoads, 'The index is read again for every call.');
    }

    /**
     * A rule row in store view 1.
     *
     * @param string $path
     * @param int $id
     * @return array<string, mixed>
     */
    private function row(string $path, int $id = 1): array
    {
        return [
            'redirect_id'      => $id,
            'request_path'     => $path,
            'target_type'      => 'url',
            'target_path'      => 'new',
            'target_entity_id' => null,
            'redirect_type'    => 301,
            'source'           => 'manual',
            'sort_order'       => 0,
            'store_id'         => 1,
        ];
    }

    /**
     * A Lookup stub that returns the given exact rows for any candidates, and the given patterns.
     *
     * @param array<int, array<string, mixed>> $exact
     * @param array<int, array<string, mixed>> $patterns
     * @return Lookup
     */
    private function lookup(array $exact = [], array $patterns = []): Lookup
    {
        $lookup = $this->createStub(Lookup::class);
        $lookup->method('hasExactRules')->willReturn($exact !== []);
        $lookup->method('findPatterns')->willReturn($patterns);
        $lookup->method('findExact')->willReturn($exact);

        return $lookup;
    }

    /**
     * The same as lookup(), as a mock the test sets expectations on.
     *
     * @param array<int, array<string, mixed>> $patterns
     * @return Lookup&\PHPUnit\Framework\MockObject\MockObject
     */
    private function lookupMock(array $patterns = []): Lookup
    {
        $lookup = $this->createMock(Lookup::class);
        $lookup->method('hasExactRules')->willReturn(false);
        $lookup->method('findPatterns')->willReturn($patterns);

        return $lookup;
    }

    /**
     * @param Lookup $lookup
     * @param bool $enabled
     * @param bool $caseSensitive
     * @param RedirectRules|null $cache
     * @return PathChecker
     */
    private function checker(
        Lookup $lookup,
        bool $enabled = true,
        bool $caseSensitive = false,
        ?RedirectRules $cache = null
    ): PathChecker {
        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => match ($path) {
                Config::XML_PATH_ENABLED        => $enabled,
                Config::XML_PATH_CASE_SENSITIVE => $caseSensitive,
                default                         => false,
            }
        );
        if ($cache === null) {
            $cache = $this->createStub(RedirectRules::class);
            $cache->method('load')->willReturn(false);
        }
        $patternIndex = new PatternIndex($cache, $lookup, new Pattern(), new PathNormaliser(), new Json());

        $config = new Config($scopeConfig, $this->createStub(\MageOS\Redirect\Model\Log\Throttle::class));

        return new PathChecker($config, new PathNormaliser(), $lookup, $patternIndex, new Pattern());
    }
}

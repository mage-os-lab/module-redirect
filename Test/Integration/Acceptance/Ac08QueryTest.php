<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\Config;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Model\Config as RedirectConfig;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;

/**
 * PLAN-I §7 AC-8: query — a path rule passes the query through (and not when keep_query = 0); a
 * query rule matches only its query.
 *
 * §6.4 step 8: with keep_query on (the default) the request's parameters are added to the target's,
 * the target's own winning on conflict. Step 3: a query rule's stored query is normalised by sorting
 * its parameters. The order of parameters in the Location is not part of the contract, so the query
 * is compared as parameters.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac08QueryTest extends MatcherTestCase
{
    /**
     * @return void
     */
    public function testAPathRulePassesTheQueryThrough(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new']);

        $result = $this->match($this->prefix . 'path', 'utm_source=mail&page=2');

        $this->assertSame((int) $rule->getRedirectId(), $result?->getRedirectId());
        $this->assertLocation($result, $this->prefix . 'new', ['utm_source' => 'mail', 'page' => '2']);
    }

    /**
     * @return void
     */
    #[Config(RedirectConfig::XML_PATH_KEEP_QUERY, 0, ScopeInterface::SCOPE_STORE, 'default')]
    public function testThePathRuleDropsTheQueryWhenKeepQueryIsOff(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new']);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'path', 'utm_source=mail'),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
    }

    /**
     * The target's own parameters stay, and win over the request's of the same name.
     *
     * @return void
     */
    public function testTheTargetsOwnParametersWinOnConflict(): void
    {
        $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new?a=target&c=3']);

        $this->assertLocation(
            $this->match($this->prefix . 'path', 'a=request&b=2'),
            $this->prefix . 'new',
            ['a' => 'target', 'b' => '2', 'c' => '3']
        );
    }

    /**
     * A query rule matches its query, in any parameter order, and nothing else.
     *
     * @return void
     */
    public function testAQueryRuleMatchesOnlyItsQuery(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'q?b=2&a=1', 'target_path' => $this->prefix . 'new']);

        $this->assertSame((int) $rule->getRedirectId(), $this->match($this->prefix . 'q', 'a=1&b=2')?->getRedirectId());
        $this->assertSame((int) $rule->getRedirectId(), $this->match($this->prefix . 'q', 'b=2&a=1')?->getRedirectId());
        $this->assertNull($this->match($this->prefix . 'q', 'a=1&b=3'), 'Another value.');
        $this->assertNull($this->match($this->prefix . 'q', 'a=1'), 'A parameter missing.');
        $this->assertNull($this->match($this->prefix . 'q'), 'No query.');
    }

    /**
     * Beside a path rule for the same path, the query rule answers its query and the path rule the rest.
     *
     * @return void
     */
    public function testAQueryRuleAndAPathRuleShareAPath(): void
    {
        $path      = $this->prefix . 'both';
        $pathRule  = $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'path']);
        $queryRule = $this->rule(['request_path' => $path . '?x=1', 'target_path' => $this->prefix . 'query']);

        $this->assertSame((int) $queryRule->getRedirectId(), $this->match($path, 'x=1')?->getRedirectId());
        $this->assertSame((int) $pathRule->getRedirectId(), $this->match($path, 'x=2')?->getRedirectId());
    }

    /**
     * Assert a Location: the store's base link URL plus the path, and exactly these parameters.
     *
     * @param MatchResultInterface|null $result
     * @param string $path
     * @param array<string, string> $parameters
     * @return void
     */
    private function assertLocation(?MatchResultInterface $result, string $path, array $parameters): void
    {
        $this->assertNotNull($result, 'Nothing matched.');
        $location = (string) $result->getLocation();
        [$base, $query] = array_pad(explode('?', $location, 2), 2, '');
        parse_str($query, $actual);
        ksort($actual);
        ksort($parameters);

        $this->assertSame($this->baseLinkUrl() . $path, $base, 'Location without its query.');
        $this->assertSame($parameters, $actual, 'Query parameters.');
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\Config;
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Model\Config as RedirectConfig;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-7: normalisation — trailing slash, URL-encoded path, case (default insensitive;
 * setting on → sensitive). AC-7 also falsifies F5.
 *
 * F5 found that url_rewrite and the new tables use a case-insensitive collation; §6.4 step 4 has the
 * default rely on it, and case_sensitive = 1 add a byte-exact check. If the column were
 * case-sensitive, the default case below would fail: that is the falsification F5 asks for.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac07NormalisationTest extends MatcherTestCase
{
    /**
     * Leading and trailing slashes are ignored, on the request and on the stored rule.
     *
     * @dataProvider slashes
     * @param string $stored
     * @param string $requested
     * @return void
     */
    #[DataProvider('slashes')]
    public function testSlashesAroundThePathAreIgnored(string $stored, string $requested): void
    {
        $rule = $this->rule([
            'request_path' => str_replace('{p}', (string) $this->prefix, $stored),
            'target_path'  => $this->prefix . 'new',
        ]);

        $this->assertAnsweredBy(
            $this->match(str_replace('{p}', (string) $this->prefix, $requested)),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function slashes(): array
    {
        return [
            'trailing slash requested' => ['{p}old-page', '{p}old-page/'],
            'leading slash requested'  => ['{p}old-page', '/{p}old-page'],
            'slashes stored'           => ['/{p}old-page/', '{p}old-page'],
        ];
    }

    /**
     * A rule written with a space or a non-ASCII letter matches the request's encoded form.
     *
     * @dataProvider encodings
     * @param string $stored
     * @param string $requested
     * @return void
     */
    #[DataProvider('encodings')]
    public function testAnEncodedRequestMatchesTheDecodedRule(string $stored, string $requested): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . $stored, 'target_path' => $this->prefix . 'new']);

        $this->assertAnsweredBy(
            $this->match($this->prefix . $requested),
            (int) $rule->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function encodings(): array
    {
        return [
            'space'     => ['old page', 'old%20page'],
            'non-ASCII' => ['café', 'caf%C3%A9'],
        ];
    }

    /**
     * Default: `Old-Page` and `old-page` are the same path, exact and wildcard.
     *
     * @return void
     */
    public function testMatchingIsCaseInsensitiveByDefault(): void
    {
        [$exact, $wildcard] = $this->mixedCaseRules();

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'old-page'),
            (int) $exact->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
        $this->assertAnsweredBy(
            $this->match($this->prefix . 'OLD-CAT/shoes'),
            (int) $wildcard->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'cat'
        );
    }

    /**
     * case_sensitive = 1: only the stored case matches, exact and wildcard.
     *
     * @return void
     */
    #[Config(RedirectConfig::XML_PATH_CASE_SENSITIVE, 1, ScopeInterface::SCOPE_STORE, 'default')]
    public function testMatchingIsCaseSensitiveWhenSwitchedOn(): void
    {
        [$exact, $wildcard] = $this->mixedCaseRules();

        $this->assertNull($this->match($this->prefix . 'old-page'), 'Exact, other case.');
        $this->assertNull($this->match($this->prefix . 'old-cat/shoes'), 'Wildcard, other case.');
        $this->assertAnsweredBy(
            $this->match($this->prefix . 'Old-Page'),
            (int) $exact->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'new'
        );
        $this->assertAnsweredBy(
            $this->match($this->prefix . 'Old-Cat/shoes'),
            (int) $wildcard->getRedirectId(),
            $this->baseLinkUrl() . $this->prefix . 'cat'
        );
    }

    /**
     * An exact rule `Old-Page` and a wildcard `Old-Cat/*`, both with capitals.
     *
     * @return RedirectInterface[]
     */
    private function mixedCaseRules(): array
    {
        return [
            $this->rule(['request_path' => $this->prefix . 'Old-Page', 'target_path' => $this->prefix . 'new']),
            $this->rule(['request_path' => $this->prefix . 'Old-Cat/*', 'target_path' => $this->prefix . 'cat']),
        ];
    }
}

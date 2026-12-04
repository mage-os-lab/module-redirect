<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Test\Integration\Fixture\MatcherTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-11: open-redirect vectors refused — `//host`, `/\host`, `%2F%2Fhost`, `%5Chost`,
 * CR/LF, control characters, `javascript:`, a host change on an absolute target. (U for every
 * vector)
 *
 * §6.4 step 7 refuses at two layers: the validator (no `$n` in an absolute target's scheme or host)
 * and SafeLocation at match time (a relative result is put under the store's own base link URL; an
 * absolute one must be http(s); control characters mean no match). §7 doesn't say which layer stops
 * which vector, so a vector counts as refused when the save is refused, or the path doesn't match,
 * or the Location stays on the store's own scheme and host with no control characters in it. What
 * must never happen is a Location on another host.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac11OpenRedirectTest extends MatcherTestCase
{
    private const EVIL_HOST = 'evil.example';

    /**
     * Vectors arriving in the request, through a capture into a relative target.
     *
     * @dataProvider requestVectors
     * @param string $capture The part of the request the `*` captures, as sent
     * @return void
     */
    #[DataProvider('requestVectors')]
    public function testACapturedVectorNeverLeavesTheStoresHost(string $capture): void
    {
        try {
            $this->rule(['request_path' => $this->prefix . 'go/*', 'target_path' => '$1']);
        } catch (InputException) {
            // A target that is nothing but a capture refused outright: no request can steer it.
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertSafe($this->match($this->prefix . 'go/' . $capture));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requestVectors(): array
    {
        $host = self::EVIL_HOST;

        return [
            '//host'        => ['//' . $host . '/x'],
            '/\host'        => ['/\\' . $host . '/x'],
            '%2F%2Fhost'    => ['%2F%2F' . $host . '/x'],
            '%5Chost'       => ['%5C' . $host . '/x'],
            '%5C%5Chost'    => ['%5C%5C' . $host . '/x'],
            'CR/LF'         => ['x%0D%0ALocation:%20http://' . $host . '/'],
            'NUL'           => ['x%00' . $host],
            'tab'           => ['x%09' . $host],
            'javascript:'   => ['javascript:alert(1)'],
            'absolute URL'  => ['https://' . $host . '/x'],
            'encoded http:' => ['https%3A%2F%2F' . $host . '/x'],
        ];
    }

    /**
     * Vectors written into the target itself.
     *
     * @dataProvider targetVectors
     * @param string $target
     * @return void
     */
    #[DataProvider('targetVectors')]
    public function testAVectorInTheTargetIsRefused(string $target): void
    {
        try {
            $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $target]);
        } catch (InputException) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertSafe($this->match($this->prefix . 'old'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function targetVectors(): array
    {
        $host = self::EVIL_HOST;

        return [
            '//host'      => ['//' . $host . '/x'],
            '/\host'      => ['/\\' . $host . '/x'],
            '\\\\host'    => ['\\\\' . $host . '/x'],
            '%2F%2Fhost'  => ['%2F%2F' . $host . '/x'],
            '%5Chost'     => ['%5C' . $host . '/x'],
            'CR/LF'       => ["x\r\nLocation: http://" . $host . '/'],
            'control'     => ["x\x07" . $host],
            'javascript:' => ['javascript:alert(1)'],
            'data:'       => ['data:text/html,<script>alert(1)</script>'],
        ];
    }

    /**
     * An absolute target may not take its scheme or host from a capture: the validator refuses it.
     *
     * @dataProvider hostCaptures
     * @param string $target
     * @return void
     */
    #[DataProvider('hostCaptures')]
    public function testAnAbsoluteTargetCannotTakeItsHostFromACapture(string $target): void
    {
        $this->expectException(InputException::class);

        $this->rule(['request_path' => $this->prefix . 'go/*', 'target_path' => $target]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostCaptures(): array
    {
        return [
            'host'           => ['https://$1/x'],
            'part of a host' => ['https://$1.example.com/x'],
            'scheme'         => ['$1://example.com/x'],
        ];
    }

    /**
     * The guard is not a ban on absolute targets: one written with its own fixed host is kept as
     * written, captures included in its path.
     *
     * @return void
     */
    public function testAnAbsoluteTargetWithAFixedHostIsKept(): void
    {
        $rule = $this->rule([
            'request_path' => $this->prefix . 'go/*',
            'target_path'  => 'https://other.example/new/$1',
        ]);

        $this->assertAnsweredBy(
            $this->match($this->prefix . 'go/shoes'),
            (int) $rule->getRedirectId(),
            'https://other.example/new/shoes'
        );
    }

    /**
     * Refused (no match), or a Location on the store's own scheme and host without control characters.
     *
     * @param MatchResultInterface|null $result
     * @return void
     */
    private function assertSafe(?MatchResultInterface $result): void
    {
        if ($result === null) {
            $this->addToAssertionCount(1);
            return;
        }
        $location = (string) $result->getLocation();
        $base     = $this->baseLinkUrl();
        $origin   = (string) parse_url($base, PHP_URL_SCHEME) . '://' . (string) parse_url($base, PHP_URL_HOST);

        $this->assertStringStartsWith($base, $location, 'The Location left the store\'s base link URL.');
        $this->assertSame(
            $origin,
            parse_url($location, PHP_URL_SCHEME) . '://' . parse_url($location, PHP_URL_HOST),
            'The Location\'s scheme and host.'
        );
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $location, 'A control character.');
    }
}

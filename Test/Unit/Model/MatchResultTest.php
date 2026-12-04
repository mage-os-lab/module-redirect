<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Unit\Model;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Model\MatchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An answer that can't be sent is refused when it is made, not when the response goes out.
 */
class MatchResultTest extends TestCase
{
    public function testARedirect(): void
    {
        $result = new MatchResult(7, RedirectMatcherInterface::STAGE_ALWAYS, 301, 'https://shop.test/new', false);

        $this->assertSame(7, $result->getRedirectId());
        $this->assertSame(RedirectMatcherInterface::STAGE_ALWAYS, $result->getStage());
        $this->assertSame(301, $result->getStatusCode());
        $this->assertSame('https://shop.test/new', $result->getLocation());
        $this->assertFalse($result->isAutomatic());
    }

    public function testGoneHasNoLocation(): void
    {
        $result = new MatchResult(null, RedirectMatcherInterface::STAGE_NOT_FOUND, 410, null, true);

        $this->assertNull($result->getRedirectId());
        $this->assertSame(RedirectMatcherInterface::STAGE_NOT_FOUND, $result->getStage());
        $this->assertSame(410, $result->getStatusCode());
        $this->assertNull($result->getLocation());
        $this->assertTrue($result->isAutomatic());
    }

    /**
     * @dataProvider sendable
     * @param int $statusCode
     */
    #[DataProvider('sendable')]
    public function testEveryRedirectCode(int $statusCode): void
    {
        $result = new MatchResult(1, RedirectMatcherInterface::STAGE_ALWAYS, $statusCode, 'https://shop.test/', false);

        $this->assertSame($statusCode, $result->getStatusCode());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function sendable(): array
    {
        return [
            '301 moved'               => [301],
            '302 found'               => [302],
            '303 see other (by hand)' => [303],
            '307 temporary'           => [307],
            '308 permanent'           => [308],
        ];
    }

    /**
     * @dataProvider unsendable
     * @param string $stage
     * @param int $statusCode
     * @param string|null $location
     * @param string $message
     */
    #[DataProvider('unsendable')]
    public function testAnAnswerThatCantBeSentIsRefused(
        string $stage,
        int $statusCode,
        ?string $location,
        string $message
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new MatchResult(1, $stage, $statusCode, $location, false);
    }

    public function testTheRefusalNamesTheStatusAndTheLocation(): void
    {
        try {
            new MatchResult(1, RedirectMatcherInterface::STAGE_ALWAYS, 410, 'https://shop.test/', false);
            $this->fail('A 410 with a location must be refused.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame(
                'A 410 answer with the location "https://shop.test/" can\'t be sent.',
                $exception->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string|null, 3: string}>
     */
    public static function unsendable(): array
    {
        $always = RedirectMatcherInterface::STAGE_ALWAYS;

        return [
            'redirect without a location' => [$always, 301, null, 'A 301 answer with no location'],
            'redirect to nothing'          => [$always, 302, '', 'A 302 answer with the location ""'],
            'gone with a location'         => [$always, 410, 'https://shop.test/', 'A 410 answer with the location'],
            '303 without a location'       => [$always, 303, null, 'A 303 answer with no location'],
            'not a redirect code'          => [$always, 304, 'https://shop.test/', 'A 304 answer'],
            'a success code'               => [$always, 200, 'https://shop.test/', 'A 200 answer'],
            'unknown stage'                => ['sometimes', 301, 'https://shop.test/', 'Unknown redirect stage'],
        ];
    }
}

<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Acceptance;

use MageOS\Redirect\Test\Integration\Fixture\StorefrontTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-7 through the storefront: the router hands the matcher what a real request carries —
 * a trailing slash, an encoded path.
 *
 * @magentoAppArea frontend
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 */
class Ac07NormalisationRequestTest extends StorefrontTestCase
{
    /**
     * @dataProvider requests
     * @param string $stored
     * @param string $requested
     * @return void
     */
    #[DataProvider('requests')]
    public function testTheRequestIsNormalisedBeforeMatching(string $stored, string $requested): void
    {
        $this->rule(['request_path' => $this->prefix . $stored, 'target_path' => $this->prefix . 'new']);

        $response = $this->send($this->prefix . $requested);

        $this->assertRedirectsTo($response, 301, $this->baseLinkUrl() . $this->prefix . 'new');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function requests(): array
    {
        return [
            'trailing slash' => ['old-page', 'old-page/'],
            'encoded'        => ['café', 'caf%C3%A9'],
        ];
    }
}

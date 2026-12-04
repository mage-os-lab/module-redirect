<?php

declare(strict_types=1);

namespace MageOS\Redirect\Test\Integration\Fixture;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Seo\Api\Sitemap\RebuildRequesterInterface;

/**
 * Seo's rebuild requester, as a recorder: counts what a change asks Seo to rebuild.
 *
 * install() makes it the preference for Seo's `@api` RebuildRequesterInterface in the running
 * test's object manager, so whatever asks for a rebuild through that interface reaches this
 * instead of the queue. Nothing of this module is replaced. Install it before the first change is
 * saved: an observer is built when the event first reaches it. The test needs application
 * isolation, so the preference goes with the object manager at the end of the test.
 */
class RebuildRequestSpy implements RebuildRequesterInterface
{
    /**
     * The types asked for, in order.
     *
     * @var string[]|null
     */
    private ?array $types = [];

    /**
     * Make the spy the requester everything in this object manager gets, and return it.
     *
     * @return self
     */
    public static function install(): self
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->configure([
            'preferences' => [RebuildRequesterInterface::class => self::class],
        ]);
        /** @var self $spy */
        $spy = $objectManager->get(RebuildRequesterInterface::class);
        $spy->forget();

        return $spy;
    }

    /**
     * Record the request.
     *
     * @param string $type
     * @return void
     */
    public function request(string $type): void
    {
        $this->types[] = $type;
    }

    /**
     * The types asked for since install() or forget().
     *
     * @return string[]
     */
    public function requests(): array
    {
        return $this->types ?? [];
    }

    /**
     * Drop what was recorded, to count only what follows.
     *
     * @return void
     */
    public function forget(): void
    {
        $this->types = [];
    }
}

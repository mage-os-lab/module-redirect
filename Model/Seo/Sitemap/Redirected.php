<?php

declare(strict_types=1);

namespace MageOS\Redirect\Model\Seo\Sitemap;

/**
 * The mark Enricher files in a sitemap item's data bag: an always-apply rule redirects this URL.
 *
 * Seo's data bag holds objects only (`DataBagInterface::updateDataBag(string, object)`), so the
 * "redirected" flag is a value object rather than a bare `true`; its presence is the whole message.
 */
class Redirected
{
}

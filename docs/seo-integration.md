# MageOS_Seo integration

MageOS_Redirect and MageOS_Seo (`mage-os/module-seo`) are installed together. A redirected URL is not
a page a search engine should index, so this module keeps such URLs out of two things Seo writes:
the **sitemap** and the **hreflang** alternates. It changes nothing else Seo outputs.

Only **always-apply** rules count. They fire on live pages. A rule that applies only on a 404, an
automatic one included, never fires on a live page, so it never changes a sitemap.

## What is kept out, and why

**The sitemap.** A sitemap tells search engines which URLs to index. A URL that answers with a
redirect contradicts that, and Search Console reports it as "Page with redirect". Each sitemap item
whose URL an active always-apply rule matches, in that item's store view, is left out. Items are
checked a chunk at a time: a store view with no active always-apply rule costs no database query, and
one with exact rules costs one query per chunk, not per item.

**Hreflang.** An hreflang set lists a page's translations. If one of them redirects, search engines
treat the set as inconsistent and may ignore all of it. A store view whose alternate URL an active
always-apply rule redirects is removed from the set, in the page head and in the sitemap. If it is
the page's own store view that is removed (the page's URL itself redirects), Seo drops the whole set,
which is right: the page is not served.

**Hreflang and the page cache.** Adding a rule purges the entity's cached pages, by entity tag, in
every store view, so the alternate leaves their head links at once. Removing or deactivating a rule
purges nothing: a cached page keeps the missing alternate until its cache entry expires or you
refresh Page Cache (**System > Cache Management**).

**Orphaned rewrites.** Core's `url_rewrite` table has no foreign key to `store`, so the rewrites of a
deleted store view can stay behind, and Seo returns them with the rest. Such a store ID has no rules
and cannot be asked about, so its entries are kept exactly as Seo produced them, and a warning in the
log names the store ID (at most once an hour per store ID): orphaned rewrites for a deleted store,
Seo's output kept. Clearing the orphaned rows is a job for the shop, not this module.

Matching uses the path alone, as the storefront does for a request without a query string. A rule
that needs a particular query string never matches here. A rule whose target cannot be resolved still
counts, because that is a misconfiguration the matcher already logs, and the URL redirects (or
fails) either way.

## Only with Seo's "MageOS SEO" sitemap generator

The sitemap part hooks into Seo's own generator, which is in use where **Stores > Configuration >
Catalog > XML Sitemap > Generation Settings** selects "MageOS SEO" (the sitemaps themselves are the
entries under **Marketing > SEO & Search > Site Map**). With Magento's core generator selected,
nothing changes:
the core generator has no hook for it, and this module does not work around that. The hreflang part
does not depend on the generator; it applies wherever Seo builds hreflang.

## Rebuilds

Seo rebuilds a sitemap when products, categories or CMS pages change, not when a redirect rule
changes. So when a rule change alters **which live URLs redirect**, this module asks Seo to rebuild
every sitemap type, through Seo's `RebuildRequesterInterface`:

- once per change event: a bulk import, a mass action or an expiry run asks once, not once per rule;
- when an active always-apply rule was added, removed, activated, deactivated, expired, or had its
  request path, store views or stage changed;
- **not** for a change of target only, for a not-found-only rule, or for an automatic rule.

Seo queues the request and returns at once; requests collapse until its `mageosSeoFeedRegenerate`
consumer runs, so while that consumer is not running the rebuild waits for it. Seo queues nothing
when no sitemap would be rebuilt (no Site Map entry on an active store view that uses the MageOS SEO
generator with "Rebuild on Change" on); those sitemaps change at their next scheduled generation.

## Canonical tags: nothing is changed

A page's canonical URL is its own URL, and an always-apply rule over that URL redirects before the
page is rendered, so no page ever shows a canonical pointing at itself while being redirected. This
module therefore does nothing to canonical output.

**One edge case.** A page served at a second URL, for example a product opened under a category
path, has a canonical pointing at its main URL. If a rule redirects that main URL, the canonical
points at a redirecting URL. The remedy is on the rule side: remove or narrow the rule, or point the
page's canonical elsewhere in Seo's settings.

## For developers: a plugin on a non-API Seo class

The hreflang filter is a plugin on `MageOS\Seo\Model\Hreflang\UrlRewriteFetcher`, which is **not**
part of Seo's API: Seo may rename or add methods in a minor release. The plugin has an `after`
method for each of its four public methods (`fetchForEntity`, `fetchForCmsGroup`,
`fetchForEntities`, `fetchForCmsGroups`), keeps each return shape, and asks `PathChecker` once per
store view in the result. An entity or group left with no store view is omitted, as Seo omits one
without a published rewrite.

`Test/Unit/Plugin/Seo/UrlRewriteFetcherContractTest` is the tripwire. It fails with "Seo's
UrlRewriteFetcher changed: review Plugin/Seo/UrlRewriteFetcherPlugin" when the class's public
methods stop being exactly those four. CI resolves the newest Seo release, so a change fails loudly
instead of silently unfiltering hreflang. When it fails, read what changed and extend the plugin; do
not delete the test. Adding a plugin method changes the plugin list, so delete the integration
sandbox before the next run (compiled interceptors hard-code plugin classes): the
`dev/tests/integration/tmp/sandbox-*` directories under the Magento root.

The sitemap part uses Seo's public API only: `ItemEnricherInterface` marks redirected items under the
data bag key `mageos_redirect`, and `ItemFilterInterface` drops them, as Seo's own NOINDEX pair does.

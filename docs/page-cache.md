# Redirects and the page cache

Magento's page cache answers a request before any router runs. So when you save an **always-apply**
rule over a URL whose page is already cached, the cached page would go on being served instead of
the redirect, until it expired. To prevent that, saving the rule purges the cached pages it now
covers. This page explains what is purged, what is not, and what to do when a page still shows.

---

## What is never cached

| Response | Why it is never stored |
|---|---|
| A redirect (301, 302, 307, 308) | Magento's built-in page cache stores only 200 and 404 responses, and core's Varnish configuration caches only 200 and 404 |
| A 410 (gone) | The same, and it is sent with `Cache-Control: no-store`, as Magento's own not-found page is |
| A 404 (not found) | Magento sends its not-found page with `no-store`, and the built-in page cache does not store it (checked on a Mage-OS 3.5 store: the same unknown URL requested twice is a cache MISS both times) |

A redirect carries no `Cache-Control` header of its own, as core's own URL-rewrite redirects don't.

Two things follow:

- **Deleting or deactivating a rule needs no purge.** Its redirect was never cached, so the next
  request for the URL gets the page again.
- **Not-found-only rules purge nothing.** They answer only requests that would be a 404, and 404s
  are not cached. (The CMS page at `/no-route`, requested directly, is an ordinary page and is
  cached; that is not how a 404 is served.)

## What is purged

Only a change that makes a URL start redirecting purges. That is an **active always-apply** rule
that:

| Change | Purged |
|---|---|
| is created | its URL, in each of its store views |
| is activated | its URL, in each of its store views |
| gets a new request path | its new URL, in each of its store views |
| gets another store view (or "All Store Views") | its URL, in the store views it gained |
| is switched from "not found only" to always-apply | its URL, in each of its store views |

Changing a rule's target, status code, expiry or comment purges nothing: its URL was redirecting
before the change and still is.

A bulk change — an import, or a mass action in the grid — purges once, for all the rules it changed,
when it ends. There is no cap on a bulk change's total: the cap below is per pattern. The expiry job
only deactivates rules, so it purges nothing.

If the purge itself fails (a cache backend that is down, say), the failure is logged at `error`
with the exception and the paths concerned, and the save still succeeds: the rules are already
committed and the rule cache already cleaned. Refresh Page Cache to make those URLs redirect now.

## How a URL becomes a purge

Pages are purged by the cache tag of the product, category or CMS page they show (`cat_p_<id>`,
`cat_c_<id>`, `cms_p_<id>`), and the rule's URL is turned into that entity through Magento's URL
rewrites (**Marketing → SEO & Search → URL Rewrites**):

- **An exact rule** (`old-jacket.html`): the URL rewrites with that request path in each store view,
  as Magento itself looks them up — with and without a trailing slash, and URL-decoded. A rule with a
  query (`old-jacket.html?colour=red`) is looked up without it; purging the product's tag clears its
  page whatever the query.
- **A pattern** (`old-category/*`): the URL rewrites starting with the text before the first `*`
  (here `old-category/`), in each store view. The rest of the pattern is not checked, so a pattern
  may purge a few pages it doesn't cover. That costs nothing but a page being cached again.
  **At most 500 products, categories and CMS pages are purged per pattern** (see below). A pattern
  that **starts with a `*`** (`*.php`, `*/old`) has no text to look pages up by, so it purges
  **nothing** and raises the inbox notice at once, naming the pattern.

Only URL rewrites that show a page count: one that redirects (301 or 302) never had a page cached
under its URL.

The tags go out through Magento's `clean_cache_by_tags` event, so whatever listens to it purges:
the built-in page cache, Magento's Varnish integration (a purge request for those tags), and CDN
modules that hook it. Cached GraphQL `route` answers for those products, categories and CMS pages
carry the same tags and are purged with them.

## What can't be purged

| Page | Why | Until… |
|---|---|---|
| A page with no product, category or CMS page URL rewrite at that URL: a custom route such as `/contact`, another module's page, a custom URL rewrite, a CMS page reached without a URL rewrite | There is no entity tag to purge it by | its cached copy expires, or the page cache is refreshed |
| A product under a category path (`women/tops/jacket.html`) in a store that doesn't store category paths as URL rewrites — Magento's default (**Stores → Configuration → Catalog → Catalog → Search Engine Optimization → Generate "category/product" URL Rewrites** = No) | Those URLs are worked out when requested, not stored, so the path can't be traced back to the product. A rule over the product's own URL (`jacket.html`) is purged as usual | as above |
| Pages beyond the first 500 under one pattern | The purge stops at 500 per pattern, so that one save can't hold up the admin or send Varnish an enormous purge. The 500 is fixed, per pattern, and not a setting | as above, or refreshing Page Cache |
| Every page of a pattern that starts with `*` | Nothing narrows the search, so no purge is attempted (an arbitrary 500 pages would be no purge at all) | as above, or refreshing Page Cache |
| A cache that doesn't listen to `clean_cache_by_tags` (a CDN or proxy that Magento doesn't purge) | Nothing tells it | its own expiry, or a purge in that service |

Varnish is purged by Magento's own Varnish integration, so it needs to be set up as Magento's page
cache: **Stores → Configuration → Advanced → System → Full Page Cache → Caching Application** set to
Varnish, with the purge hosts configured. This module's tests run against the built-in page cache;
the Varnish purge itself is core's and is not exercised by them.

When a pattern covers more than 500 pages, or starts with a `*`, the module says so in two places:

- **The admin inbox** (the bell): **Some cached pages were not cleared for new redirects**, naming the
  patterns. The inbox needs the `Magento_AdminNotification` module; without it the notice isn't
  shown.
- **The system log**: a warning starting `MageOS_Redirect:`, listing them. It is always written,
  whether or not the inbox is available.

## When a page still shows instead of redirecting

The cached copy goes by itself when it expires: after **Stores → Configuration → Advanced → System
→ Full Page Cache → TTL for public content** (one day unless changed). From then on the URL
redirects.

To make it redirect now, **in the admin**: **System → Cache Management**, tick **Page Cache**, choose
**Refresh** and **Submit**. That clears every cached page, and Varnish too when it is the caching
application.

**On the server**, a developer can do the same:

```bash
bin/magento cache:clean full_page
```

## The "Redirect Rules" cache

The module keeps its own cache type, **Redirect Rules** under **System → Cache Management**: compiled
patterns, and whether each store view has any active rules (so a store with none costs a request no
database query). Every rule change cleans it whole. Refreshing it by hand is safe at any time; the
next request rebuilds what it needs. It never touches the page cache, and refreshing the page cache
never touches it. A request that was rebuilding an entry while a rule changed doesn't save what it
read before the change: every clean writes a fresh generation token, and an entry is saved only if
the token is the one the request read before it started building.

## For developers

Every rule change ends in one `mageos_redirect_rules_changed` event, whose `change` is a
`MageOS\Redirect\Model\RulesChange`: each changed rule's state before and after. The rule cache is
cleaned and pages purged by `Observer\Cache\CleanAfterRulesChanged` on that event; what to purge is
decided in `Model\Cache\PagePurger`.

Code that saves or deletes many rules should run the work inside
`MageOS\Redirect\Model\Cache\ChangeBuffer::collect()` (internal, and may change in a minor release),
so the caches are cleaned and pages purged once at the end instead of once per rule:

```php
$this->changeBuffer->collect(function () use ($rules): void {
    foreach ($rules as $rule) {
        $this->redirectRepository->save($rule);
    }
});
```

- `collect()` returns whatever the work returns.
- A `collect()` inside another one joins it: only the outermost dispatches.
- If the work throws, the changes already saved are still dispatched, then the exception is
  rethrown unchanged.
- Don't open a database transaction of your own around the work. A save reports its change when its
  transaction commits, and a transaction committed after `collect()` has returned would report each
  save on its own.

A rule written without the repository or the rule's resource model (by SQL, say) reports no change,
so neither the rule cache nor the page cache hears of it. Refresh both in Cache Management afterwards.

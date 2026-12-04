# MageOS_Redirect

A redirect manager for Magento Open Source and Mage-OS: exact and wildcard rules per store, rules that
apply only when a page is not found, automatic redirects for products that are no longer for sale,
expiry and hit counts, an admin grid, a REST API and CSV import/export. It works with
[MageOS_Seo](https://github.com/mage-os-lab/module-seo): a redirected URL leaves Seo's sitemap and
hreflang output.

GraphQL's `route` query (headless storefronts) is answered by a separate module,
`mage-os/module-redirect-graph-ql`.

## What it does

- **Rules** for a store, or for all stores. A rule is a request path (exact, or with `*` wildcards whose
  matches you reuse in the target as `$1`, `$2`, ...) and a target: a path, a URL, or a product,
  category or CMS page. The status is 301, 302, 307 or 308, or 410 Gone.
- **Two kinds of rule, two hook points.** *Always-apply* rules run before Magento's own URL rewrites, so
  a rule beats a live page. *Only-when-not-found* rules run only where Magento would answer 404, so
  they can never hide a page that exists.
- **Precedence you can predict.** The most specific rule wins; a **Priority** number breaks ties; the
  admin's Test a URL page and `bin/magento redirect:test` show which rule answers a URL and why.
- **Automatic redirects**, off until you turn them on: a disabled product's address goes to one of its
  categories, and a deleted, hidden or website-removed product's addresses are saved as rules.
- **Expiry and hit counts.** A rule can switch itself off on a date; every served rule is counted, so
  you can find the ones nobody uses. Expiry runs from Magento's cron, hourly; without cron, rules
  never switch off.
- **Admin, REST, CSV, CLI.** One validation behind all of them.
- **Cheap when idle.** A store with no active rule in a stage costs a request no database query.

Why it is built this way, and what it deliberately does not do:

- It is **not a 404 log**: it does not record what visitors could not find.
- It **does not change canonical tags**: an always-apply rule redirects before a page renders, so no page
  shows a canonical of a URL it redirects ([docs/seo-integration.md](docs/seo-integration.md) has the one
  edge case).
- It **keeps a redirect out of the page cache**, and purges a cached page the moment a rule starts to
  redirect it ([docs/page-cache.md](docs/page-cache.md)).
- It **never sends a visitor off-site by accident**: every location passes an open-redirect guard
  ([docs/matching.md](docs/matching.md#safety)).

## Install

```bash
composer require mage-os/module-redirect
bin/magento module:enable MageOS_Redirect
bin/magento setup:upgrade
bin/magento cache:flush
```

In production mode, also run `bin/magento setup:di:compile` and `bin/magento setup:static-content:deploy`
after `setup:upgrade`, as for any module.

`mage-os/module-seo` (^2.0) is required: the menu entry sits under **Marketing > SEO**, and the sitemap
and hreflang integration hooks into it. The module adds three tables (`mageos_redirect`,
`mageos_redirect_store`, `mageos_redirect_hit`) and a cache type, **Redirect Rules**. **Keep that cache
type enabled**: with it off, every storefront request rebuilds the rule index.

To remove it, disable the module and run `setup:upgrade`; the tables and the rules stay until you drop
them.

## Quick start

1. Open **Marketing > SEO > Redirects** and press **Add Redirect**.
2. Request Path `old-page.html`, Redirect To *URL or path*, target `new-page.html`, Redirect Type `302`,
   Store *All Store Views*. Save.
3. Press **Test a URL**, enter `/old-page.html`, and see the rule answer. Then request the URL in a
   browser.
4. When you are sure, change the type to `301`. (Browsers and search engines keep a 301 for a long time and
   deleting the rule does not recall it, so test with a temporary redirect first.)

A wildcard: Request Path `old-category/*`, target `new-category/$1` sends `/old-category/shoes/red` to
`/new-category/shoes/red`. A rule that never hides a live page: switch on **Only When Not Found**.

## Configuration

**Stores > Configuration > MageOS SEO > Redirects**, per store view. Full table in
[docs/admin.md](docs/admin.md#settings).

| Setting | Default | |
|---|---|---|
| Enable Redirects | Yes | No: nothing is checked, rules are kept. |
| Match Case | No | Yes: `Old-Page` no longer matches a rule for `old-page`. |
| Keep the Query String | Yes | The request's parameters are added to the target; the target's own win. |
| Count Hits | Yes | One small write per served rule; turn it off for very heavy redirect traffic. |
| Redirect Disabled Products / Removed Products | No | The two automatic redirects ([docs/automatic-redirects.md](docs/automatic-redirects.md)). |
| If the Category Is Not Available | Home page | Home page, 410, 404 or a custom URL. Google may read many home-page redirects as soft 404s. |
| Keep Automatic Redirects For (Days) | empty | Empty keeps them for ever; Google advises at least a year. |

Permissions (**System > Permissions > User Roles**) are three resources under Marketing > SEO >
Redirects: view, **Save Redirects** and **Delete Redirects**, plus **Redirects Configuration** for the
settings. The REST API and the CSV import use the same grants.

## Command line

```bash
bin/magento redirect:test https://shop.example/old-page --store=default
```

Prints which rule answers, in which stage, what it would send and why any other rule was skipped. It
counts nothing and changes nothing. Exit code 0 a rule applies, 1 none applies, 2 bad input.

## REST

Routes under `/rest/V1/mageos-redirect/redirects`: search, read, create, update and delete by ID, and
create/update/delete **by request path** for systems that do not keep rule IDs.

```bash
BASE=https://shop.example.com/rest/V1/mageos-redirect/redirects
curl -X PUT "$BASE/by-path" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"redirect": {"request_path": "spring-sale.html", "target_path": "sale.html", "store_ids": [1, 2]}}'
```

Sending it twice leaves one rule. Every route, the fields, the ACL and bulk (`/async/bulk/...`) are in
[docs/rest-api.md](docs/rest-api.md). The bulk routes are core's asynchronous API. The bulk `POST`
has been run on a test store (100 rules in one request, all saved); the others haven't, and the
module's automated tests don't call the asynchronous API. That page says which is which.

## Bringing existing rules in

There is no importer for another redirect tool; put your rules into the module's CSV format (a spreadsheet
is enough) and import them under **System > Data Transfer > Import**, entity **Redirect Rules**:

```csv
request_path,target,redirect_type,store_view_code,not_found_only,is_active,expires_at,comment,source,sort_order
shop/old-chair.html,chairs/oak-chair.html,301,all,0,1,,,manual,
shop/old-table.html,product:TBL-100,301,all,0,1,,,manual,
blog/2019/*,journal/$1,301,all,0,1,,blog moved,manual,
```

The file is checked whole and written whole: one bad row refuses it, with every problem listed by row
number. Products, categories (by name path or ID) and CMS pages are referenced by something that
survives a move between installations. What export writes, import reads.
[docs/import-export.md](docs/import-export.md) has the columns, the behaviours (Add/Update, Replace,
Delete) and a worked example.

## Extending

`Api/` is the contract: `RedirectMatcherInterface` (ask whether a URL is redirected, the one matching
service behind the storefront, GraphQL and the admin tools), `HitRecorderInterface` (count a served
rule), `RedirectRepositoryInterface` and the data interfaces. Every rule change ends in one
`mageos_redirect_rules_changed` event. See [docs/extending.md](docs/extending.md), including how to add
a target type.

## Documentation

| | |
|---|---|
| [docs/matching.md](docs/matching.md) | How a request is matched: stages, wildcards, precedence, priority, targets, safety, cost |
| [docs/admin.md](docs/admin.md) | The grid, the form, Test a URL, settings, permissions |
| [docs/automatic-redirects.md](docs/automatic-redirects.md) | Disabled and removed products; why it is off by default and why the fallback is the home page |
| [docs/rest-api.md](docs/rest-api.md) | Every route, by-path semantics, ACL, bulk |
| [docs/import-export.md](docs/import-export.md) | CSV columns, behaviours, categories, a worked example |
| [docs/page-cache.md](docs/page-cache.md) | What is purged, what cannot be |
| [docs/seo-integration.md](docs/seo-integration.md) | Sitemap and hreflang; canonical; the Seo class the module plugs |
| [docs/expiry-and-hits.md](docs/expiry-and-hits.md) | Expiry by cron, the counters, finding dead rules |
| [docs/extending.md](docs/extending.md) | The matcher API, the hit recorder, change events, adding a target type |
| [CHANGELOG.md](CHANGELOG.md), [SECURITY.md](SECURITY.md) | |

## Compatibility

- PHP 8.3, 8.4 or 8.5.
- Magento Open Source / Mage-OS with `magento/framework` ^103.0.7 (Magento 2.4.7 and newer, and the
  Mage-OS releases built on them). CI resolves the supported versions of Magento and the newest MageOS_Seo
  within `^2.0`. The 2.4.7 leg is currently left out of CI because Composer refuses that release's
  `league/flysystem` on a security advisory; the module itself declares 2.4.7 as its floor.
- MageOS_Seo ^2.0 (required). The sitemap part works with Seo's own "MageOS SEO" sitemap generator; with
  Magento's core generator selected nothing changes there. Hreflang works wherever Seo builds it.
- Optional: `magento/module-webapi-async` for the bulk REST routes.
- Themes: the module has no storefront templates, so Luma, Blank and Hyvä behave the same. Redirects are
  answered before layout. Worker runtimes (FrankenPHP and the like): request-scoped state resets after
  each request.

Magento's Varnish and built-in page cache are purged through `clean_cache_by_tags`; a CDN that does not
listen to it is not purged ([docs/page-cache.md](docs/page-cache.md)).

## Licence

OSL-3.0. See `LICENSE`.

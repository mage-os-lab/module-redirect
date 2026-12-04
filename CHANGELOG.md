# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). Releases are cut from git tags —
the tag is the source of truth for the version (composer.json carries no
hardcoded version field).

## [Unreleased]

## [1.0.0] - 2026-12-05

First release.

### Added

- **Rules.** Exact and wildcard (`*`, up to five, reusable in the target as `$1`…`$n`) redirect rules, per
  store view or for all store views, with the status 301, 302, 307, 308 or 410 Gone. Targets are a path or
  URL, or a product, category or CMS page resolved per store view when the rule fires. An optional
  expiry date and a comment.
- **Two stages.** Always-apply rules (a router ahead of Magento's URL rewrites, so a rule wins over a
  live page) and not-found-only rules (a not-found handler, so they never hide a page that exists).
- **Precedence.** The most specific rule wins; a **Priority** (`sort_order`, lower wins, 0 for manual
  rules and 10 for automatic ones) breaks ties. A hand-written 303 (a manual rule edited to 303 in the
  database) answers 303 to the store's home page.
- **Query strings.** Optionally carried over to the target, the target's own parameters winning;
  query-specific rules.
- **Safety.** An open-redirect guard on every location; a loop guard that skips any answer, a rule's
  or an automatic one, that would redirect a URL to itself; wildcards matched without regular
  expressions; requests over 8,192 bytes match nothing; case-sensitive matching as a setting.
- **Automatic redirects**, off by default: a disabled product's address goes to one of its categories, and
  a deleted, hidden or website-removed product's addresses are saved as rules, with a fallback (home
  page, 410, 404 or a custom URL) when the category is unavailable and an optional lifetime.
- **Expiry and hit counts.** An hourly job switches expired rules off; every served rule is counted
  (once per request, outside the rule row, with an off switch) so unused rules can be found.
- **Admin.** A grid under Marketing > SEO > Redirects with filters, mass actions, Expired, Hits and
  Last Hit columns; a form; **Test a URL**; settings under Stores > Configuration > MageOS SEO >
  Redirects; three permissions plus one for the settings. A stored value the admin cannot show as valid
  is never shown as valid.
- **CLI.** `bin/magento redirect:test <url> [--store=<code>]`.
- **REST API.** Search, read, create, update and delete by ID, and create/update/delete by request path;
  bulk through Magento's asynchronous API.
- **CSV import and export** as the "Redirect Rules" entity (Add/Update, Replace, Delete), checked and
  written whole, with categories by name path or ID, a category-target choice on export and a
  notification when a shared name path had to be exported as an ID.
- **MageOS_Seo integration.** Redirected URLs are kept out of Seo's sitemap and hreflang output, and a
  sitemap rebuild is requested when the set of redirected live URLs changes.
- **Page cache.** A cached page is purged when a rule starts to redirect it; a "Redirect Rules" cache type.
- **Extension points.** `RedirectMatcherInterface`, `HitRecorderInterface`, `RedirectRepositoryInterface`
  and the data interfaces under `Api/`; the `mageos_redirect_rules_changed` event.
- **Documentation** under `docs/`; i18n source phrases (`en_US`) and en_GB and nl_NL drafts.

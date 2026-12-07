# CLAUDE.md — MageOS_Redirect

Orientation for an AI agent or a new contributor. It points into `README.md` and `docs/` rather than
repeating them.

## What this module is, and is not

A redirect manager for Magento 2 / Mage-OS (`mage-os/module-redirect`, `MageOS_Redirect`):
- exact and wildcard (`*`) rules, per store view, with `$1…$n` captures in the target;
- **always-apply** rules (checked before Magento's own URL rewrites) and **not-found-only** rules
  (checked only when Magento would answer 404);
- targets: a path or URL, or a product, category or CMS page resolved per store view;
- **priority** (`sort_order`) to break ties between equally specific rules;
- automatic redirects for disabled and removed products (both off by default);
- rule expiry and hit counts;
- an admin grid under MageOS_Seo's menu, a REST API, CSV import/export, `redirect:test`;
- keeps redirected URLs out of MageOS_Seo's sitemap and hreflang output.

GraphQL's `route` query is answered by a separate module, `mage-os/module-redirect-graph-ql`.

It is **not** a 404 log, and it does not change canonical tags (`docs/seo-integration.md` says why
none is needed). Source-specific importers (another redirect tool's format) are deliberately not built:
the CSV format is the way in.

## Design points that must not drift

Each of these was decided, usually after a defect or a review finding. The reason is the point; read it
before changing the thing.

- **Two hook points, never one.** Always-apply rules are a router in the frontend `RouterList`
  (sort order 18, ahead of `urlrewrite`). Not-found-only rules are a `NoRouteHandler`: a 404 is decided
  by controllers forwarding to `noroute`, so no router can know a page is missing.
- **The handler is registered in the global `etc/di.xml`, never `etc/frontend/di.xml`.** Core
  declares `NoRouteHandlerList`'s list globally, and an area's argument replaces the global one
  whole: declared per area, it removed core's 404 handler and every storefront 404 looped into a
  500. The handler checks the area itself. `RequestFlowWiringTest` asserts core's handler is still
  in the list.
- **The admin grid's data source is registered in the global `etc/di.xml` too**, for the same reason:
  core declares `CollectionFactory`'s `collections` globally. Declared in `etc/adminhtml/di.xml`, it
  left every other admin grid (CMS, customers, orders, other modules') without its collection.
  `AdminGridWiringTest` asserts core's grids still resolve. Before adding an item to any core array
  argument, check where core declares it (`bin/magento dev:di:info <class> <area>` shows the result).
- **One matcher.** `Api\RedirectMatcherInterface` answers every caller — router, handler,
  `redirect:test`, Test a URL, GraphQL. Never match a path anywhere else. `Model\PathChecker` is the
  one sanctioned second entry point (many paths at once, for Seo's sitemap and hreflang); it reuses
  the matcher's steps and `PatternIndex`, never its own matching.
- **`PathChecker` holds no memo.** It runs inside Seo's long-lived `mageosSeoFeedRegenerate`
  consumer, which may never reset request state; anything it remembered would go stale.
- **No SQL outside resource models.** Matching reads go through `ResourceModel\Redirect\Lookup`.
- **0 queries when nothing applies.** A store view with no active rule in a stage costs the router
  nothing, and the off switch reads nothing; the sibling suites' query counts depend on it.
- **The redirect controller reads only the request-scoped match holder,** never a target from the
  request — otherwise it is an open redirect. Every location passes `SafeLocation`, and then the loop
  guard (`Matcher::redirectsToItself()`): a rule's answer in `answer()` and `seeOtherAnswer()`, an
  automatic one (the product redirect, a fallback) through `loopsBack()`. An answer built anywhere
  else must pass both.
- **Request-scoped state implements `ResetAfterRequestInterface`** (long-lived workers). The hit
  recorder's once-per-request memory is one of them.
- **Wildcards are matched without a regular expression** (leftmost literal placement, linear time), so
  no request path can make matching backtrack. A request over 8,192 bytes (path without its leading `/`, plus query) matches
  nothing, in both stages; the cap is the matcher's (`Matcher::MAX_REQUEST_LENGTH`).
- **Precedence: specificity first, then priority.** Exact: query-specific > store view > all store views
  > `sort_order` ascending > lowest ID. Patterns: longest literal prefix > fewest `*` > store view >
  all store views > `sort_order` > lowest ID. Priority never overrides specificity; an exact rule always
  beats a pattern. New automatic rules get priority 10, manual 0.
- **A hand-written 303.** Nothing offers 303 (the validator refuses it on every save path). A *manual*
  rule whose row was edited to 303 answers 303 to the store's home page, whatever its target; an
  *automatic* one holding 303 is invalid and skipped. The admin opens such a rule with an empty
  "Choose a type" select and refuses a save that doesn't pick one.
- **An invalid stored value is never shown as valid in the admin** (Redirect Type, Redirect To, the
  settings selects, the two toggles): an empty option, required, and a refused save. Read paths log it;
  nothing silently coerces it. Don't "fix" a null or an odd stored value by defaulting it.
- **Category 0** (the installation root) has no page: it is allowed on a rule for all store views or one
  that includes a store whose root is 0, never applies elsewhere (the rule is skipped), and is refused on
  a rule limited to stores that have a real root.
- **CSV categories** are a name path (core's `CategoryProcessor` form) or an ID; an import never creates
  categories; an ambiguous or unknown path refuses the row; an export writes name paths unless the
  admin chose ID, and writes `category:<id>` (with a Major notification when a shared path caused it)
  so the file always imports back.
- **One change event, `mageos_redirect_rules_changed`** (`Model\RulesChange`): every rule change —
  save, delete, bulk flush, expiry run — ends in exactly one, and the rule cache, page purge and
  sitemap rebuild all hang off it. Bulk code runs inside `ChangeBuffer::collect()` and never wraps it
  in its own transaction.
- **Hits live outside the rule row** (`mageos_redirect_hit`); counting never cleans a cache or changes
  `updated_at`. A caller calls `HitRecorderInterface::record()` once per response and neither checks the
  switch nor catches: the recorder does both, and logs a failure at `critical` (throttled).
- **Expiry is a cron job,** not a matching condition, so the rule cache never depends on the clock; a
  rule can serve up to an hour past its date.
- **The hreflang filter plugs a non-API Seo class** (`UrlRewriteFetcher`).
  `Test/Unit/Plugin/Seo/UrlRewriteFetcherContractTest` fails if that class's public methods
  change. Don't delete it to make CI green — review the plugin.
- **The plugin list is frozen.** Adding, moving or removing a plugin needs the integration sandbox
  deleted before the next run (compiled interceptors hard-code plugin classes).
- **The GraphQL `route` plugin lives in the other module** and follows four steps (always-apply, core,
  core's null/exception, not-found stage). It asks this module's matcher; keep `RedirectMatcherInterface`
  and `MatchResultInterface` stable for it.

## Layout

| Path | What |
|---|---|
| `Api/` | The contract (`@api`): repository, matcher, hit recorder, data interfaces |
| `Controller/Router.php`, `Router/NoRouteHandler.php` | The two hook points |
| `Controller/Redirect/Index.php` | Sends an answer held in `MatchHolder`: a not-found-stage match, or an always-apply 410 |
| `Model/Http/RequestMatcher.php`, `Model/Http/MatchHolder.php` | The storefront rules the router, handler and controller share (GET/HEAD, path, store, counting); the request-scoped holder |
| `Model/Matcher.php`, `Model/MatchResult.php` | The one matcher (`docs/matching.md`); `decide()` explains as well as answers |
| `Model/Redirect/` | `Validator` (the only validation), `PathNormaliser`, `Pattern`, `PatternIndex` (compiled wildcards and per-store "any rules?" flags, in the Redirect Rules cache), `StoredFlags` |
| `Model/Target/` | `Resolver` (target to location), `SafeLocation` (the open-redirect guard), `QueryMerger`, `UrlParts` |
| `Model/PathChecker.php` | Which of many paths an always-apply rule redirects; no memo |
| `Model/Explain.php`, `Ui/TestUrl/` | Why a URL matched or didn't, for `redirect:test` and Test a URL (`Inspector` checks input, `Narrator` words it); counts nothing |
| `Model/RedirectRepository.php`, `Model/Redirect.php`, `Model/ResourceModel/` | Persistence; `Redirect/Lookup` holds every matcher read; `Hit` and `Expiry` are the counter and expiry writes |
| `Model/Hit/Recorder.php` | `HitRecorderInterface`: the counter, once per request |
| `Model/Expiry/Deactivator.php`, `Cron/ExpireRules.php` | Hourly expiry (batches of 500, one event) |
| `Model/Cache/` | `ChangeBuffer` (bulk → one event), `PagePurger`, `TagCleaner`, `RewriteEntities`, `Type/RedirectRules` (the "Redirect Rules" cache type) |
| `Model/RulesChange.php`, `Observer/Cache/` | The change event's payload; its dispatch and the cache clean |
| `Model/Automatic/`, `Plugin/Automatic/`, `Observer/Automatic/` | Disabled-product redirect (`ProductRedirect`), removed-product rules (`RewriteCapture`, `RuleCreator`), `CategoryChooser`, `Fallback`, `StoreRootCategory` |
| `Model/Seo/`, `Plugin/Seo/`, `Observer/Seo/` | The MageOS_Seo integration: sitemap enricher and filter, hreflang plugin, rebuild requests |
| `Model/Import/`, `Model/Export/`, `etc/import.xml`, `etc/export.xml` | CSV: `Planner` plans the whole file, `RuleWriter` writes it; `CategoryPaths`, `TargetReference`, `FormulaGuard`; export filters |
| `Model/Config.php`, `Model/Config/` | Every setting, typed; source and backend models (invalid values are refused) |
| `Model/Log/Throttle.php` | Once-per-hour logging per rule |
| `Console/Command/TestCommand.php` | `redirect:test` (proxies in `etc/di.xml`, static `configure()`) |
| `Controller/Adminhtml/Redirect/`, `Block/Adminhtml/`, `Ui/`, `view/adminhtml/` | The admin: grid, form, mass actions, Test a URL; `Ui\Message\ErrorList` maps field codes to labels |
| `etc/` | `db_schema.xml` and its whitelist, `di.xml` (global: preferences, the not-found handler, the admin grid's data source, the plugin list), `events.xml`, `acl.xml`, `webapi.xml`, `crontab.xml`, `cache.xml`, `config.xml`, area folders |
| `i18n/` | `en_US.csv` is the source phrase list; `en_GB.csv` and `nl_NL.csv` are drafts for review |
| `Test/Unit/`, `Test/Integration/` | Unit tests; integration tests, with `Acceptance/Ac*Test.php` one per acceptance criterion and `Fixture/` the shared bases |
| `docs/` | Everything a merchant or developer reads (indexed in `README.md`) |

## Where the docs live

`README.md` (install, quick start, the index of the rest); `docs/matching.md`, `admin.md`,
`automatic-redirects.md`, `rest-api.md`, `import-export.md`, `page-cache.md`, `seo-integration.md`,
`expiry-and-hits.md`, `extending.md`. When behaviour changes, change the page that owns it in the same
commit; the admin-facing wording lives in `i18n/en_US.csv` too. The design reasoning and the build
history are in the PLAN-I file under `plans/` of the parent repository, not in the module.

## Checks

From the test rig root (`/home/mark/testing`), with the module linked as `MageOS Redirect`:

```bash
bin/test-unit app/code/MageOS/Redirect/Test/Unit
bin/test-unit app/code/MageOS/Redirect/Test/Unit --filter MatcherTest
bin/test-integration app/code/MageOS/Redirect/Test/Integration
bin/php-run sh -c 'cd app/code/MageOS/Redirect && /var/www/html/vendor/bin/phpcs -q -s --standard=phpcs.xml.dist'
bin/php-run sh -c 'cd app/code/MageOS/Redirect && /var/www/html/vendor/bin/php-cs-fixer fix --dry-run --diff --allow-risky=yes --using-cache=no --config=.php-cs-fixer.dist.php'
```

PHPStan, the module's own PHPUnit (`--exclude-group magento-generated`) and Infection (thresholds 70 / 85)
run with the module's own tool versions in a throwaway copy of the module with `composer install`, as CI
does; the recipe is in the build plan, §10.1. Integration runs share one sandbox: stagger rig starts,
and delete the sandbox after any plugin-list change.

**What only CI proves:** PHP 8.5, the Magento legs other than the rig's Mage-OS 3.5 (the oldest,
2.4.7-p10, included), and `setup:di:compile`. The rig also cannot prove Varnish
purging (core's `clean_cache_by_tags` observer, read but not exercised), a real FrankenPHP worker
(AC-20 proves the reset contract), cron scheduling (the expiry class is invoked directly), the browser
rendering of the admin form's captions and notices, or other MageOS_Seo releases within `^2.0`.

## Conventions

- Injected services only; no ObjectManager, no static helpers. Every public method has PHPDoc that
  says why; keep existing PHPDoc when editing.
- A resource model for every query; the validator for every rule check.
- Unit tests for every class, integration tests for anything touching the database, DI or HTTP. Tests
  carry both `@dataProvider` and `#[DataProvider]` (and `@group` plus `#[Group]`); integration-test
  properties are nullable; `createStub()` unless a test sets expectations; `@magentoAppArea frontend`
  for storefront code; a test doubling a generated class is in the `magento-generated` group (and the
  Infection exclude). No tests for core behaviour or the hand-written i18n CSVs.
- Integration tests build catalogue data with `Test/Integration/Fixture/BuildsCatalog`'s `category()` and
  `product()`. Before building, they give core's category/product rewrite link plugin the URL finder
  the admin's saves use: on 2.4.7, saving a product with categories in a storefront-area test fails in
  core otherwise. `rebuildCategoryProductStoragePlugin()`'s PHPDoc says why. Don't switch a test's
  area mid-test to get admin behaviour: the object manager merges preferences, so admin ones stay.
- US spelling in admin text, British in code, comments and docs. Admin wording: "Store", not "Store
  View"; labels, not codes.
- Infection thresholds (70 / 85) are never lowered to pass, and tool configs are never tuned to
  turn red green.

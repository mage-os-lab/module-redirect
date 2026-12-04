# Extending MageOS_Redirect

This page is for developers who build on the module: asking whether a URL is redirected, reading
and writing rules from PHP, counting a hit from your own entry point (a PWA endpoint, an API), reacting
to rule changes, and, with more effort, adding a kind of target. It also says where the extension
surface ends, so you do not build on something that may change in a minor release.

**What the contract is.** Everything under `Api/` is marked `@api` and follows semantic versioning:
a change that breaks it is a major release. Nothing outside `Api/` is. The classes this page
mentions that are *not* `@api` (`Model\Explain`, `Model\PathChecker`, `Model\Cache\ChangeBuffer`,
`Model\Config`, the `Model\Config\Source` and `Ui\` classes) are internal: they are not under `Api/`,
so the compatibility promise doesn't cover them. They work as described today and may change in a
minor release.

---

## Ask whether a URL is redirected: `RedirectMatcherInterface`

`MageOS\Redirect\Api\RedirectMatcherInterface` is the one matching service. The storefront router, the
not-found handler, `redirect:test`, the admin's Test a URL page and the GraphQL module
(`mage-os/module-redirect-graph-ql`) all call it, so your code answers a URL exactly as they do. The
rules it applies (stages, wildcards, precedence, priority, targets, the open-redirect guard) are in
[matching.md](matching.md).

```php
use MageOS\Redirect\Api\RedirectMatcherInterface;

$result = $this->matcher->match(
    'old-page.html',                           // path relative to the store view's base URL, store code removed
    'utm_source=mail',                         // query string without "?", or ''
    (int) $store->getId(),                     // the store view
    RedirectMatcherInterface::STAGE_ALWAYS     // or STAGE_NOT_FOUND
);

if ($result !== null) {
    $result->getStatusCode(); // 301, 302, 307, 308 or 410 (303: see below)
    $result->getLocation();   // absolute, already through the open-redirect guard; null for 410
    $result->getRedirectId(); // the rule, or null for the automatic disabled-product redirect
    $result->getStage();      // STAGE_ALWAYS or STAGE_NOT_FOUND
    $result->isAutomatic();   // a stored automatic rule, or the disabled-product redirect
}
```

Things to know:

- **There are two stages and you ask for one at a time.** `STAGE_ALWAYS` is what applies whether or
  not a page exists; ask it *before* you resolve the URL yourself. `STAGE_NOT_FOUND` is what applies
  only when nothing serves the URL; ask it *after* you found nothing, and it ends with the automatic
  disabled-product redirect. This is what the GraphQL plugin does around core's `route`
  resolver, and it is the pattern for any other entry point.
- **It matches; it does not count.** Counting is `HitRecorderInterface`'s job (next section).
- **It does not look at the HTTP method.** The storefront asks only about GET and HEAD; deciding that is
  the caller's job.
- **The location is safe to send as it is.** It is absolute and has passed the guard, so do not
  re-validate it, and do not build a location from a rule's fields yourself: that bypasses the guard.
- **A 410 has no location.** Answer it as your channel answers "gone"; GraphQL's `route`, which has no
  "gone", answers `null`.
- **A 303 can occur.** A manual rule whose row was edited to 303 in the database answers
  `getStatusCode() === 303` with the home page as location ([matching.md](matching.md#a-hand-written-303)).
  Treat any 3xx with a location as a redirect rather than listing four codes.
- **A request longer than 8,192 bytes** (path plus query) matches nothing, in either stage
  ([matching.md](matching.md#very-long-requests)).
- **Off switch.** With *Enable Redirects* off for the store view it returns `null` and reads nothing.
- **Cost.** 0 queries when the store view has no active rule in the stage, otherwise at most one for the
  exact lookup and one more for an entity target (the table is in [matching.md](matching.md#what-it-costs)).
  It remembers its answers for the rest of the request and resets between requests in a long-lived
  worker (`ResetAfterRequestInterface`).

### Replacing the matching

Because every caller asks the interface, a DI `preference` on `RedirectMatcherInterface` changes the
answers everywhere at once, the storefront and GraphQL included:

```xml
<preference for="MageOS\Redirect\Api\RedirectMatcherInterface" type="Vendor\Module\Model\MyMatcher"/>
```

Do this only to replace the matching, never to add to it; to add behaviour, decorate by delegating to
`MageOS\Redirect\Model\Matcher` from your class. Two obligations come with it: a result's location must
be one your own code has put through an open-redirect guard (the stock matcher uses
`Model\Target\SafeLocation`), and the sitemap/hreflang check (`Model\PathChecker`, internal) does *not*
go through the interface, so a replaced matcher does not change what leaves Seo's output. Prefer a
preference to a plugin on `Model\Matcher` or on the router classes: the interface is the contract, those
classes are internal and may change in a minor release.

---

## Count a hit: `HitRecorderInterface`

`MageOS\Redirect\Api\HitRecorderInterface::record(int $redirectId, int $storeId): void` is the one
place a served rule is counted ([expiry-and-hits.md](expiry-and-hits.md)). If your own entry point
serves an answer that `match()` returned, call it **once per response**, and only when
`$result->getRedirectId()` is not null:

```php
if ($result->getRedirectId() !== null) {
    $this->hitRecorder->record($result->getRedirectId(), $storeId);
}
```

- **Do not check `count_hits` and do not wrap it in a `try`.** The recorder checks the store view's
  *Count Hits* switch, catches every failure and logs it at `critical` (at most once per rule per hour),
  and never throws: a counter must not break a redirect.
- **Once per request and store view.** The recorder remembers what it counted in this request, so a GraphQL
  request that asks `route` for one URL under three aliases counts one hit, and calling it twice by
  mistake does not double-count.
- **Do not call it for asking.** `redirect:test`, Test a URL and the sitemap check count nothing; a
  health check or a preview of yours should not either.
- **One write, no read.** An `INSERT ... ON DUPLICATE KEY UPDATE` on `mageos_redirect_hit`, outside the
  rule row, so counting never changes a rule's `updated_at` or cleans a cache.

---

## Read and write rules: `RedirectRepositoryInterface`

`save`, `getById`, `getList` (with `SearchCriteria`), `delete`, `deleteById`, and the by-path pair
`saveByPath` and `deleteByPath` ([rest-api.md](rest-api.md) describes their semantics; the REST routes
are these methods). Data is `Api\Data\RedirectInterface`, with scalar getters only. `hits`, `last_hit_at`,
`created_at` and `updated_at` are read-only and ignored on save.

Every save path, yours included, runs `Model\Redirect\Validator` (inside the repository), the module's one
validation: the admin, REST, import and CLI use it too, so a rule your code writes cannot be one the
admin would refuse. It throws `InputException` naming each field.

Creating a rule from your own code (here, a wildcard for all store views):

```php
use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\Redirect\Api\Data\RedirectInterfaceFactory;
use MageOS\Redirect\Api\RedirectRepositoryInterface;

class MoveSaleSection
{
    public function __construct(
        private readonly RedirectInterfaceFactory $redirectFactory,
        private readonly RedirectRepositoryInterface $redirectRepository
    ) {
    }

    public function execute(): void
    {
        $redirect = $this->redirectFactory->create()
            ->setRequestPath('sale/*')
            ->setTargetType(RedirectInterface::TARGET_TYPE_URL)
            ->setTargetPath('offers/$1')
            ->setRedirectType(301)
            ->setStoreIds([0]);

        // Validated before it is written; an InputException names each refused field.
        $this->redirectRepository->save($redirect);
    }
}
```

The fields and their defaults are the REST fields ([rest-api.md](rest-api.md#a-rule)).
To update a rule, fetch it with `getById()`, change it and `save()` it. Don't create a model and set
an ID on it: that also updates the stored rule, but it is easy to overwrite one by mistake.

If you save or delete **many** rules, run the work inside `Model\Cache\ChangeBuffer::collect()`, so the
caches are cleaned, pages purged and the sitemap rebuilt once instead of once per rule
([page-cache.md](page-cache.md#for-developers) has the contract and the rules for it).

**Do not write to `mageos_redirect` with SQL.** A rule written around the repository and the resource
model reports no change: the Redirect Rules cache, the page cache and the sitemap never hear of it.
(Likewise, a hand-written 303 on a wildcard rule needs the Redirect Rules cache cleaned by hand.)

---

## React to rule changes: `mageos_redirect_rules_changed`

Every change to the rules (a save, a delete, a bulk flush, an expiry run) ends in exactly one
`mageos_redirect_rules_changed` event. The module's own cache clean, page purge and sitemap rebuild are
observers on it; so can yours be:

```xml
<event name="mageos_redirect_rules_changed">
    <observer name="vendor_module_purge_cdn" instance="Vendor\Module\Observer\PurgeCdn"/>
</event>
```

```php
/** @var \MageOS\Redirect\Model\RulesChange $change */
$change = $observer->getEvent()->getData(\MageOS\Redirect\Model\RulesChange::EVENT_KEY); // 'change'

foreach ($change->getChanges() as $entry) {
    // $entry['redirect_id'], $entry['before'], $entry['after']; either side is null for a
    // created or a deleted rule. A side has request_path, store_ids (0 = all), is_wildcard,
    // literal_prefix, not_found_only and is_active.
}
$change->affectsAlwaysApplyRules(); // an active always-apply rule appeared, went, or changed path/stores/stage
```

`RulesChange` is internal, so its payload may gain keys in a minor release; read the ones you need and
ignore the rest. The event fires after the commit. One event carries a whole bulk, so an observer should
handle a list, not assume one rule. The event is the signal for the same purge your CDN needs as the
page cache: the module purges by entity tag through `clean_cache_by_tags`, which a CDN module may already
hook ([page-cache.md](page-cache.md)).

---

## Adding a target type

A rule's target type (`url`, `product`, `category`, `cms_page`) is a closed set in this release, not an
extension point: no registry or DI array lists the types, and the code that knows them is spread over the
module. That is deliberate (a target type decides what a rule may send a visitor to, so it sits behind
the one validator and the one open-redirect guard), but it means a new type is a change to the module,
best made as a contribution to it. If you only need one more *kind of destination*, consider first
whether a `url` rule does it: the REST API and import take any path or `http`/`https` URL, and
`product:`/`category:`/`cms_page:` references are conveniences over IDs that differ between installations.

If you do add one (call it `blog_post`), these are the places that name the types; each needs the new
case, and a unit test, because a miss in any one is a silent gap rather than an error:

| Where | What it needs |
|---|---|
| `Api/Data/RedirectInterface` | A `TARGET_TYPE_BLOG_POST` constant (a new constant is a minor change; the `target_type` column is `varchar(16)`, so the value must fit, and `etc/db_schema.xml` needs no change) |
| `Model/Redirect/Validator` (`TARGET_TYPES`, the entity-ID checks) | Accept it; require `target_entity_id` |
| `Model/Target/Resolver::resolve()` | Resolve it to a path in a store view, or throw `UnresolvableTargetException::ENTITY_UNAVAILABLE` so the rule is skipped and the next rule answers. The result is not yet safe: `SafeLocation` runs after it |
| `Model/ResourceModel/Redirect/Lookup` (`REWRITE_ENTITY_TYPES`, `findEntityPath()`, `joinPublishedState()`) | How the entity's URL and "is it published here" are read. This is where SQL belongs, in a resource model |
| `Model/Config/Source/TargetType` | The option for the admin form's *Redirect To* select |
| `view/adminhtml/ui_component/mageos_redirect_form.xml`, `Controller/Adminhtml/Redirect/Save` (the `target_*_id` field map), `Ui/DataProvider/Redirect/FormDataProvider` | The field that picks the entity, and its posting |
| `Ui/Component/Listing/Column/Target`, `Ui/Message/ErrorList` | The grid cell's wording and the field label in admin messages |
| `Model/Import/TargetReference` and `RowParser` | A `blog_post:<identifier>` reference in the CSV: resolve it on import, write it on export, including the `product:#12` style marker for a missing entity |
| `Model/Automatic/*`, `Matcher`, `PathChecker` | Probably nothing: automatic rules only ever target categories (`Matcher`'s fallback handling is category-specific), and `PathChecker` matches on the path alone and never resolves a target. Read both before relying on that |
| `i18n/` and the docs ([matching.md](matching.md#targets), [rest-api.md](rest-api.md), [import-export.md](import-export.md), [admin.md](admin.md)) | The new phrases and the new type in each table |

Two rules from the design apply to the new type as to the old: an entity that is missing, off, or without a
URL in the store view makes the rule **not match** (it is skipped, and the skip is logged at most once an
hour), and the location comes from stored data (a rule's own URL or the entity's rewrite), never from
the request, so a visitor cannot steer a rule elsewhere. If your type needs a new plugin, the
integration sandbox must be deleted before the next test run, because compiled interceptors hard-code
plugin classes.

---

## Other seams

- **A second Seo enricher or filter.** The module's own sitemap integration is an `ItemEnricherInterface`
  and an `ItemFilterInterface` registered in MageOS_Seo's `Generator` arguments under the item name
  `mageos_redirect` ([seo-integration.md](seo-integration.md)). Yours register the same way under your own
  name; do not replace ours.
- **The redirect controller.** `Controller\Redirect\Index` reads only the request-scoped `MatchHolder`,
  never a request parameter, and is not an extension point: a controller that took a target from the
  request would be an open redirect.
- **Config.** Read settings through `Model\Config` (internal) or `ScopeConfigInterface` with the
  `mageos_redirect/...` paths in [admin.md](admin.md#settings), per store view.
- **Logging.** Warnings and criticals are throttled per rule through `Model\Log\Throttle`; reuse it for
  anything your code logs from a request path that a visitor can repeat.

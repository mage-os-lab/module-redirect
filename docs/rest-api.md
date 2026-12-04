# The REST API

Everything the admin grid does with redirect rules can be done over Magento's REST API: create,
read, search, update and delete rules, and — for a system that knows URLs but not rule IDs — create,
update and remove them **by request path**. This page covers every route, the fields of a rule, the
permissions each route needs, what a refused request looks like, and how to send many rules at once.

All routes are under `/rest/V1/mageos-redirect/redirects` and call
`MageOS\Redirect\Api\RedirectRepositoryInterface`, so a PHP module gets the same behaviour by
injecting that interface.

---

## Before you start

The examples use two shell variables:

```bash
BASE=https://shop.example.com/rest/V1/mageos-redirect/redirects
TOKEN=...   # see "Authentication" below
```

The store code in the URL (`/rest/default/V1/…`, `/rest/all/V1/…`) makes no difference here: a
rule names its own store views in `store_ids`, and every route reads and writes rules for all store
views.

---

## Authentication and permissions

Each route needs one of three ACL resources. They are separate, so an integration that only reports
on redirects can be given read access alone.

| ACL resource | Admin label (under Marketing › SEO) | Routes |
|---|---|---|
| `MageOS_Redirect::redirect` | Redirects | `GET` search, `GET` by ID |
| `MageOS_Redirect::redirect_save` | Redirects › Save Redirects | `POST`, `PUT` by ID, `PUT` by path |
| `MageOS_Redirect::redirect_delete` | Redirects › Delete Redirects | `DELETE` by ID, `DELETE` by path |

A request without the resource is answered `401` with `The consumer isn't authorized to access
%resources.`

**An integration (recommended for other systems).** In the admin, **System › Extensions ›
Integrations › Add New Integration**; on the **API** tab set **Resource Access** to **Custom** and
tick **Marketing › SEO › Redirects**, plus **Save Redirects** and **Delete Redirects** if the
integration writes. Save, then **Activate** to get its access token. Since Magento 2.4.4 an
integration's access token is accepted as a bearer token only when **Stores › Configuration ›
Services › OAuth › Consumer Settings › Allow OAuth Access Tokens to be used as standalone Bearer
tokens** is **Yes**; otherwise sign requests with OAuth 1.0a.

**An admin user's token.** With two-factor authentication on (Magento's default), an admin token
comes from the two-factor flow, not from `/V1/integration/admin/token`; an integration avoids that.
The admin user's role must include the resources above.

---

## A rule

A rule is sent and returned as a `redirect` object. Field names are snake_case.

| Field | Type | On save | Notes |
|---|---|---|---|
| `redirect_id` | int | leave it out on `POST`; taken from the URL on `PUT /:redirectId`; ignored by `PUT /by-path` | A `POST` that carries the ID of an existing rule updates that rule, as core's CMS page and block APIs do, and one that carries an unknown ID answers 404. To copy a fetched rule into a new one, remove its `redirect_id` first. |
| `request_path` | string | **required** | The path to redirect, relative to the store view's base URL, without the store code: `old-page.html`, `blog/*`. Stored without leading or trailing `/`, with `**` read as `*` and a `?query` part's parameters sorted, so `/Old/?b=2&a=1` is stored as `Old?a=1&b=2`. At most 255 characters and five `*`. A `*` on its own is allowed only with `not_found_only`. Matching is explained in [matching.md](matching.md). |
| `target_type` | string | default `url` | `url`, `product`, `category` or `cms_page`. |
| `target_path` | string or null | required for `url` | A path relative to the store view's base URL, or an `http`/`https` URL. May use `$1` to `$5` for the request path's `*` captures, in the path and query only, never in the scheme or host. At most 1,024 characters. |
| `target_entity_id` | int or null | required for `product`, `category`, `cms_page` | The product, category or CMS page ID; its URL is looked up per store view when the rule fires. Category `0` (the installation root) has no page, so a rule with it never redirects ([matching.md](matching.md#category-0)). |
| `redirect_type` | int | default `301` | `301`, `302`, `307`, `308`, or `410` (gone: the not-found page with status 410, no target needed). |
| `not_found_only` | bool | default `false` | `false`: applies before Magento's own URLs, even over a live page. `true`: applies only when Magento would answer 404. |
| `is_active` | bool | default `true` | |
| `expires_at` | string or null | default `null` (never) | UTC, exactly `YYYY-MM-DD HH:MM:SS`, a future date. An hourly job deactivates the rule once it has passed ([expiry-and-hits.md](expiry-and-hits.md)). |
| `comment` | string or null | | A note for people; never used in matching. At most 65,535 bytes of valid UTF-8. |
| `source` | string | default `manual` | `manual` (admin, REST, import) or `auto` (created by the module for a removed product). |
| `sort_order` | int | default `0` | The rule's priority: a whole number from 0 to 4294967295. When two rules are equally specific the lower number wins ([matching.md](matching.md#priority)). A rule created by the module for a removed product has 10. A value that isn't a whole number, or is below 0, is refused (`400`). |
| `store_ids` | int[] | **required** | The store view IDs the rule applies to; `[0]` for all store views. |
| `hits` | int | read-only | How often the rule has been served, across store views. |
| `last_hit_at` | string or null | read-only | When it was last served, UTC. |
| `created_at`, `updated_at` | string | read-only | UTC. |

**Read-only fields are accepted and ignored.** A rule you fetched can be sent back as it is: `hits`,
`last_hit_at`, `created_at` and `updated_at` are kept as stored whatever the request says, and the
response shows the stored values.

**One rule per request path, store view and source.** A second `manual` rule for `old-page.html` in
store view 1 is refused with the ID of the rule already there (`400`). Store view IDs are compared
exactly: a rule for `[0]` and a rule for `[1]` on the same path can both exist, and in store view 1
the store view's own rule wins. Paths are compared as the database compares them, so by default
`Old-Page` and `old-page` are the same path.

---

## Create a rule — `POST /`

```bash
curl -X POST "$BASE" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{
    "redirect": {
      "request_path": "spring-sale.html",
      "target_path": "sale.html",
      "redirect_type": 301,
      "store_ids": [1]
    }
  }'
```

The response is the saved rule:

```json
{
  "redirect_id": 12,
  "request_path": "spring-sale.html",
  "target_type": "url",
  "target_path": "sale.html",
  "redirect_type": 301,
  "not_found_only": false,
  "is_active": true,
  "source": "manual",
  "sort_order": 0,
  "store_ids": [1],
  "hits": 0,
  "created_at": "YYYY-MM-DD HH:MM:SS",
  "updated_at": "YYYY-MM-DD HH:MM:SS"
}
```

Fields that are null (`expires_at`, `comment`, `target_entity_id`, `last_hit_at` here) are left out
of a response, as everywhere in Magento's REST API.

A pattern with captures, a category target and a not-found-only rule:

```bash
# blog/2019/launch → https://blog.example.com/2019/launch
-d '{"redirect": {"request_path": "blog/*", "target_path": "https://blog.example.com/$1", "store_ids": [0]}}'

# old-shoes.html → category 15's URL in each store view
-d '{"redirect": {"request_path": "old-shoes.html", "target_type": "category", "target_entity_id": 15, "store_ids": [0]}}'

# only when Magento would answer 404, and only until a future date (UTC, YYYY-MM-DD HH:MM:SS)
-d '{"redirect": {"request_path": "promo/*", "target_path": "promotions.html", "not_found_only": true,
     "expires_at": "<a future date>", "store_ids": [1, 2]}}'
```

---

## Read a rule — `GET /:redirectId`

```bash
curl "$BASE/12" -H "Authorization: Bearer $TOKEN"
```

Answers the rule, with its current `hits` and `last_hit_at`, or `404` when there is no rule 12.

---

## Search — `GET /`

Takes Magento's `searchCriteria`. The answer is `{"items": [...], "search_criteria": {...},
"total_count": N}`, where `total_count` counts every match, not only the page.

`-G` with `--data-urlencode` keeps curl from reading the brackets as a pattern:

```bash
# Every rule for spring-sale.html
curl -G "$BASE" -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][field]=request_path' \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][value]=spring-sale.html'

# The rules that apply in store view 1: its own and the all-store-view ones
curl -G "$BASE" -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][field]=store_id' \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][value]=0,1' \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][conditionType]=in'

# Active rules nobody has reached: hits = 0, oldest first, 50 a page
curl -G "$BASE" -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][field]=hits' \
  --data-urlencode 'searchCriteria[filterGroups][0][filters][0][value]=0' \
  --data-urlencode 'searchCriteria[filterGroups][1][filters][0][field]=is_active' \
  --data-urlencode 'searchCriteria[filterGroups][1][filters][0][value]=1' \
  --data-urlencode 'searchCriteria[sortOrders][0][field]=created_at' \
  --data-urlencode 'searchCriteria[sortOrders][0][direction]=ASC' \
  --data-urlencode 'searchCriteria[pageSize]=50' \
  --data-urlencode 'searchCriteria[currentPage]=1'
```

Any field of a rule can be filtered and sorted on, `hits` and `last_hit_at` included, with Magento's
conditions (`eq`, `neq`, `like`, `in`, `gt`, `gteq`, `lt`, `lteq`, `null`, `notnull`, …).

**The `request_path` filter compares the stored form.** The filter value is not normalised: it is
compared with the stored path (no leading or trailing `/`, `**` read as `*`, a `?query` part's
parameters sorted) as the database compares strings, by default ignoring case. Search for
`spring-sale.html`, not `/spring-sale.html/`; a `like` filter works on the stored form too. (The
by-path routes below do normalise the path you send.)

Useful filters:

| To find | Filter |
|---|---|
| Rules changed since a date | `updated_at` `gteq` that date, as `YYYY-MM-DD HH:MM:SS` (UTC) |
| Rules that expire, or have expired | `expires_at` `notnull` |
| Rules a job has deactivated after expiry | `is_active` `eq` `0` and `expires_at` `lteq` the current UTC time |
| Not-found-only rules | `not_found_only` `eq` `1` |
| Automatic rules | `source` `eq` `auto` |
| Rules for a store view | `store_id` (below) |

**`store_id`** is not a field of a rule but a filter on its `store_ids`. It takes `eq` (the default),
`in`, `neq` and `nin`, with store view IDs (`in` and `nin` as a comma-separated list); any other
condition, or a value that is not an ID, is refused with `400`. IDs are exact: `store_id` `eq` `0`
finds the rules for all store views, not every rule, which is why "the rules that apply in store
view 1" above asks for `0,1`. As with Magento's CMS page and block searches, `store_id` is combined
with the other filters by AND even when it is in a filter group with them.

---

## Update a rule — `PUT /:redirectId`

```bash
curl -X PUT "$BASE/12" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"redirect": {"target_path": "sale-2026.html", "is_active": true}}'
```

The ID comes from the URL. **Only the fields you send change**; the others keep their stored values.
Send `null` to clear `expires_at`, `comment`, `target_path` or `target_entity_id`. The whole rule,
as it will be stored, must still be valid — so changing `target_type` to `product` needs a
`target_entity_id` too. Answers the saved rule, or `404` when there is no rule 12.

`store_ids`, when sent, replaces the rule's store views.

---

## Delete a rule — `DELETE /:redirectId`

```bash
curl -X DELETE "$BASE/12" -H "Authorization: Bearer $TOKEN"
```

Answers `true`, or `404` when there is no rule 12. The rule's hit counts go with it.

---

## Create or update by path — `PUT /by-path`

For a system that keeps its own list of moved URLs and wants the store to follow it, without
storing rule IDs:

```bash
curl -X PUT "$BASE/by-path" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"redirect": {"request_path": "spring-sale.html", "target_path": "sale.html", "store_ids": [1, 2]}}'
```

The module looks for rules with the same `request_path` (in its stored form, so `/spring-sale.html/`
finds `spring-sale.html`) and the same `source` (default `manual`) that apply to **any** of the given
store views:

| Rules found | Result |
|---|---|
| none | A new rule is created. |
| one | That rule is updated: the fields sent change, and its `store_ids` become the ones sent. |
| more than one | `400`, naming the rules. Send stores only one of them covers, or update them by ID. |

A `redirect_id` in the body is ignored. Answers the saved rule. The same request sent twice leaves
one rule.

---

## Remove by path — `DELETE /by-path`

```bash
curl -X DELETE -G "$BASE/by-path" -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'request_path=spring-sale.html' \
  --data-urlencode 'store_id=2' \
  --data-urlencode 'source=manual'
```

Removes store view 2 from the rule for `spring-sale.html` that covers it. If that was the rule's last
store view, the rule is deleted. `source` is optional (`manual` by default); `store_id` is exact, so
`0` removes the all-store-views rule's link, not every store view. Answers `true`, or `404` when no
rule with that path and source covers that store view.

The parameters are in the query string because Magento ignores the body of a `DELETE` request.

Removing a store view never re-checks the rest of the rule, so it also works on a rule whose
`expires_at` has passed.

---

## When a request is refused

| Status | When |
|---|---|
| `400` | A field is invalid, the rule would duplicate another, a by-path save matches more than one rule, or the database failed (see below). |
| `401` | The token is missing, or lacks the route's ACL resource. |
| `404` | No rule has that ID, or no rule matches a by-path delete. |

**A database failure returns a generic message**: `Could not save the redirect rule.`, `Could not
delete the redirect rule.` or, for a by-path removal of one store, `Could not remove store
%1 from redirect rule %2.` The cause (a lock timeout, a missing table, …) is in the store's log, with
the exception, and never in the response: a database's own error text names tables and keys.

Every validation message names the field it is about. Magento returns a message with its values
apart, as `%1`, `%2` placeholders and a `parameters` list:

```json
{
  "message": "\"request_path\" has %1 \"*\" wildcards; the most a rule may have is %2.",
  "parameters": [6, 5]
}
```

With more than one problem, all are reported at once, under `errors`:

```json
{
  "message": "One or more input exceptions have occurred.",
  "errors": [
    {"message": "\"target_path\" is required when \"target_type\" is url: the path or URL to redirect to.", "parameters": []},
    {"message": "\"store_ids\" is required: list the store IDs the rule applies to, or use [0] for all stores.", "parameters": []}
  ]
}
```

What is refused:

- `request_path` empty, over 255 characters, with more than five `*`, a `*` on its own on a rule
  that is not `not_found_only`, or containing a control character (a line break, a tab, …);
- `target_type` not one of the four; a `url` rule without `target_path`, or an entity rule without
  `target_entity_id` (a `410` rule needs neither);
- `target_path` with a control character, with white space at its start or end (it is refused, not
  trimmed), over 1,024 characters, with a scheme other than `http` or `https` (`javascript:`,
  `data:`, `ftp:`, …), an `http(s)` URL without a host, a user name, a password or a `\` in the
  host part (`https://user@partner.example/`), a `$n` in the scheme or host, a `$n` beyond the
  request path's `*` count (or `$0`), or leading back to the request path itself (`old` → `/old/`,
  `old/*` → `old/$1`);
- `redirect_type` not one of `301`, `302`, `307`, `308`, `410` (a `303` too: it can only be written
  into the database by hand, and such a rule answers 303 to the home page,
  [matching.md](matching.md#a-hand-written-303)); `source` not `manual` or `auto`;
- `sort_order` not a whole number from 0 to 4294967295;
- `target_entity_id` 0 with `target_type` `category` (the installation root) on a rule limited to
  store views whose store has a root category of its own; it is accepted for `store_ids` `[0]`, and
  for a store view of a store whose root category is 0;
- `store_ids` empty, or naming a store view that doesn't exist;
- `expires_at` not in the format `YYYY-MM-DD HH:MM:SS`, or not in the future;
- `comment` over 65,535 bytes, or not valid UTF-8;
- a second rule for the same `request_path`, store view and `source`.

**A rule whose `expires_at` has passed** is refused on save until `expires_at` is set to a later time
or to `null`, so an expired rule can't be sent back over REST unchanged: to edit it, send a new
future date or none. The expiry job keeps the date when it deactivates a rule, so to reactivate one,
send `is_active` and a new `expires_at` together. The one exception is a save whose only change is
switching an active rule off (`is_active` `false`): that skips the date check, so an expired rule
that is still active can be switched off.

---

## Many rules at once

With Magento's asynchronous API (`Magento_WebapiAsync`), every route that writes has a bulk form:
send an array, get a bulk ID back at once, and the rules are saved by the `async.operations.all`
queue consumer (run by cron, or `bin/magento queue:consumers:start async.operations.all`).

```bash
curl -X POST "https://shop.example.com/rest/async/bulk/V1/mageos-redirect/redirects" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '[
    {"redirect": {"request_path": "a.html", "target_path": "x.html", "store_ids": [0]}},
    {"redirect": {"request_path": "b.html", "target_path": "y.html", "store_ids": [0]}}
  ]'
```

| Single route | Bulk route | Each array item |
|---|---|---|
| `POST /` | `POST /rest/async/bulk/V1/mageos-redirect/redirects` (run on a test store) | `{"redirect": {…}}` |
| `PUT /:redirectId` | `PUT …/redirects/byRedirectId` (not exercised) | `{"redirect": {"redirect_id": 12, …}}` |
| `DELETE /:redirectId` | `DELETE …/redirects/byRedirectId` (not exercised) | `{"redirect_id": 12}` |
| `PUT /by-path` | `PUT …/redirects/by-path` | `{"redirect": {…}}` |
| `DELETE /by-path` | `DELETE …/redirects/by-path` | `{"request_path": "…", "store_id": 2, "source": "manual"}` |

Only the bulk `POST` has been run against a store: one request of 100 rules answered `202`, and the
consumer saved all 100. The two routes marked *not exercised* — the bulk `PUT` and the bulk `DELETE`
by ID — take their paths from core's naming of a route with a path parameter, so check them on
yours before relying on them. The by-path bulk routes are core's generated ones too and haven't
been run either, and the module's automated tests don't call the asynchronous API.

The bulk route uses the same ACL resource as the single one. Each item is validated and saved on its
own, exactly as the single route would; an item that is refused is marked failed with its message,
and the others are still saved. Follow a bulk with `GET /rest/V1/bulk/{bulk_uuid}/status`.

For bringing a large set of rules in from another system once, the CSV import is usually simpler
([import-export.md](import-export.md)).

---

## Caching and what happens after a write

A saved or deleted rule takes effect on the next request: the module cleans its own rule cache and
purges cached pages that the rule now redirects ([page-cache.md](page-cache.md)). If MageOS_Seo
generates the store's sitemaps, a change to an always-apply rule also queues a sitemap rebuild, so
redirected URLs leave the sitemap ([seo-integration.md](seo-integration.md)).

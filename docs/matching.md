# How a request is matched

This page explains, for merchants and developers, how MageOS_Redirect decides whether a storefront
URL is redirected and where to: which rules are looked at, in what order, how `*` patterns and
`$1…$n` work, what happens to the query string, and why a rule sometimes does not fire. It ends
with how to check a URL yourself (Test a URL, `redirect:test`) and what matching costs.

Everything here is done by one class, `MageOS\Redirect\Model\Matcher`, behind
`MageOS\Redirect\Api\RedirectMatcherInterface`. The storefront router, the not-found handler, the
`redirect:test` command, the admin's Test a URL page and the GraphQL module all ask it, so a URL is
answered the same way everywhere.

---

## The two stages

Every rule belongs to one of two stages:

| Stage | Rules | When it is asked |
|---|---|---|
| **Always apply** | rules with "not found only" off | On every GET and HEAD request, **before** Magento's own URL rewrites. A rule here wins over a live product, category or CMS page at the same URL. |
| **Not found only** | rules with "not found only" on | Only when Magento would otherwise answer 404. A live page is never redirected by these rules. |

Other HTTP methods (POST, PUT, …) are never redirected.

When no not-found-only rule answers, the not-found stage ends with the automatic redirect for
disabled products, if it is switched on (see `docs/automatic-redirects.md`).

### 404s the not-found stage cannot see

Not-found-only rules run inside Magento's own not-found handling. A 404 that never reaches it can't
be redirected by them:

- a page that answers 404 by itself rather than handing over to Magento's not-found page — for
  example the CMS `no-route` page requested directly, MageOS_Aeo's `llms.txt` documents, MageOS_Agentic's
  `.well-known` documents, Mollie's Apple Pay validation file, `robots.txt` and `security.txt`;
- anything that isn't a storefront page request: the admin, REST, the media and static file URLs
  your web server serves without Magento;
- a URL your web server or CDN answers itself.

To redirect one of those, an **always-apply** rule works for most: it runs before Magento's own URL
rewrites and before most of the routers that answer 404 by themselves. It does **not** run before
the routers that answer first, which are ahead of the redirect router (sort order 18): Mollie's
Apple Pay file, `robots.txt` and `security.txt`, and MageOS_Aeo's `llms.txt`. Neither stage ever
sees those URLs; redirect them in your web server.

## Step by step

For a request path `P` (relative to the store view's base URL, store code removed), query string
`Q` and store view `S`, in one stage:

1. **Off switch.** With *Enable Redirects* off for the store view
   (`mageos_redirect/general/enabled` = 0), nothing matches and the database is not read.
2. **Stage.** Only the active rules of the stage being asked, for store view `S` or for all store
   views.
3. **Candidates.** The path is looked up as requested and URL-decoded, each with leading and
   trailing `/` removed: `/caf%C3%A9/` is looked up as `caf%C3%A9` and as `café`. When the request
   has a query string, each is also looked up with the query appended, its parameters sorted:
   `?b=2&a=1` becomes `?a=1&b=2`. (`+` in a path is a plus sign, not a space.)
4. **Exact rules first**, in one database query. If several match, the best wins (see
   [Precedence](#precedence)).
5. **Patterns**, only when no exact rule answered (see [Patterns](#patterns-)).
6. **The target.** A path or URL target has `$1…$n` replaced. A product, category or CMS page
   target becomes that page's URL in store view `S`. If the page is missing, switched off, or has no
   URL in `S`, **the rule doesn't match**: it is skipped as if it weren't there, the **next rule in
   precedence order answers instead**, and the skip is logged (at most once an hour per rule).
7. **The open-redirect guard** (see [Safety](#safety)). A location it refuses also makes the rule
   not match: the next rule answers, and the refusal is logged.
8. **The query string.** With *Keep the Query String* on (`mageos_redirect/general/keep_query`, the
   default), the request's parameters are added to the target's (see [Query strings](#query-strings));
   the automatic product redirect gets the same treatment, so its answer carries the query string too.
9. **The answer.** 301, 302, 307 or 308 with the location; or 410 with Magento's not-found page
   and no location. (A manual rule an admin has changed to 303 in the database answers differently:
   see [A hand-written 303](#a-hand-written-303).)

A rule's expiry date plays no part in matching: the hourly expiry job switches expired rules off
(`docs/expiry-and-hits.md`), so a rule can go on answering for up to an hour after its date.

## Normalisation: how a rule's path is stored

You can type a request path with or without slashes around it. Before it is saved it is put in one
form, so a rule saved from the admin, over REST or by import is found the same way:

| Typed | Stored |
|---|---|
| `/old-page/` | `old-page` |
| `blog/**/post` | `blog/*/post` (`**` is the same as `*`) |
| `search?q=shoes&page=2` | `search?page=2&q=shoes` (parameters sorted) |
| `old/?ref=mail` | `old?ref=mail` |
| `old?` | `old` |

Case and encoding are kept as typed. Exact rules match whether you type the path encoded or not
(step 3 looks up both); **patterns match the decoded path**, so write them decoded: `old category/*`,
not `old%20category/*`.

### Upper and lower case

By default `Old-Page` and `old-page` are the same URL. Exact rules are compared by the database,
whose collation ignores case; patterns are compared ignoring case too.

Switch on *Match Case* (`mageos_redirect/general/case_sensitive`) and a rule only matches a request
whose path has exactly the same case.

Two things the setting does not change, because the database decides them. The rule table takes
the database's default collation; every common one ignores case and most also ignore accents.
`SHOW CREATE TABLE mageos_redirect` shows which one yours is.

- **`Old` and `old` can't be two rules** for the same store view and source, case-sensitive or not.
  Uniqueness follows the collation, which ignores case.
- **With case-insensitive matching, the collation usually also treats accented letters as equal**
  to unaccented ones (`é` and `e`, for example) for exact rules. Patterns, and the sitemap check,
  only ignore case. If that matters for your URLs, switch on *Match Case*.

## Patterns (`*`)

A `*` in a request path matches any run of characters, `/` included:

| Rule | Matches | Doesn't match |
|---|---|---|
| `old-cat/*` | `old-cat/shoes`, `old-cat/shoes/red` | `old-cat`, `x/old-cat/shoes` |
| `*.php` | `index.php`, `shop/index.php` | `index.php5` |
| `blog/*/comments` | `blog/2024/my-post/comments` | `blog/comments` |

A pattern always covers the whole path, from the first character to the last. Each `*` is a
capture you can use in a path or URL target as `$1`, `$2`, … in order. Each `*` takes as few
characters as it can while the rest still matches:

| Rule | Target | Request | Redirects to |
|---|---|---|---|
| `old-cat/*` | `new-cat/$1` | `old-cat/shoes/red` | `new-cat/shoes/red` |
| `a/*/b/*` | `x/$1/$2` | `a/one/b/two/b/three` | `x/one/two/b/three` |
| `product?id=*` | `p/$1` | `product?id=42` | `p/42` |

Captured text is URL-encoded on its way into the target, one path segment at a time: a `/` stays a
path separator, but a space becomes `%20`, and `:`, `?`, `#`, `&`, `@` and `\` are encoded, so a
capture can never change the target's host, scheme or query.

Limits (checked when a rule is saved): at most five `*`; a target can't use more `$n` than the path
has `*`; a bare `*` (every URL) is allowed only on a not-found-only rule; no `$n` in a target's
scheme or host.

Patterns are matched by finding each literal in turn, leftmost first, rather than by a regular
expression, so no request path can make matching slow; a path that isn't valid UTF-8 matches no
pattern, and the log says so (at most once an hour).

A `?query` part on a pattern makes it query-specific: it only matches a request that has a query
string, compared with the request's sorted query.

### Query-specific rules match the whole query

A query-specific rule, exact (`search?q=shoes`) or a pattern, is compared with the request's
**whole** sorted query string. `/search?q=shoes&utm_source=mail` does not match `search?q=shoes`: a
tracking parameter defeats the rule. Test a URL (below) shows whether a given URL matches. To match
however many other parameters the request carries, write a pattern with a `*` around the parameter
you care about: `search?*q=shoes*` matches `search?fbclid=1&q=shoes&utm_source=mail` (and
`search?q=shoes2`, as the `*` is not bounded). An exact rule on the bare path (`search`) would
answer first, because exact rules win over patterns, so don't keep one beside it.

## Precedence

When more than one rule matches, the first difference down the list decides. The most specific
rule wins; only when rules are equally specific does their **priority** (see below) decide.

**Exact rules:**

1. A query-specific rule (`search?q=shoes`) before a path-only one (`search`).
2. A rule for the store view before a rule for all store views.
3. The lower priority number.
4. The lowest rule ID.

For example, with rules `search` (all store views) and `search` (English store view), a request for
`/search` in the English store view uses the English rule, whatever their priorities; with
`search?q=shoes` added for all store views, `/search?q=shoes` uses that one, whatever its store view.

**Patterns** (only when no exact rule answered):

1. The longest text before the first `*` (`blog/2024/*` before `blog/*` before `*`).
2. The fewest `*` (`a/*` before `a/*/*`).
3. A rule for the store view before a rule for all store views.
4. The lower priority number.
5. The lowest rule ID.

So with `blog/*` → `news/$1` and `blog/2024/*` → `archive/$1`, `/blog/2024/post` goes to
`archive/post` and `/blog/2023/post` to `news/2023/post`, whatever the two rules' priorities.

An exact rule always wins over a pattern, however specific the pattern, and whatever its source or
priority: an automatic exact rule beats a manual pattern. A rule that is skipped in step 6 or 7
hands over to the next rule in this same order — including from the last exact rule to the first
pattern.

### Priority

Every rule has a **priority** (the `sort_order` field; **Priority** in the admin), a whole number
from 0 up. When two rules are equally specific, the **lower number wins**; if the numbers are equal
too, the lower rule ID does. It never overrides specificity: a rule with priority 99 for the store
view still beats a rule with priority 0 for all store views, and `blog/2024/*` still beats `blog/*`.

| Rule | Priority |
|---|---|
| Added in the admin, over REST or by import | 0 unless you set one |
| Created by the module for a removed product | 10 |

So where a manual rule and an automatic one are equally specific, the manual one wins, as long as
you leave both at their defaults; give an automatic rule a lower number than a manual one and it
wins instead. The automatic rule is only created for a URL that has no rule yet, so the case is rare.
Test a URL (below) names each rule's priority, so the order is visible.

Priorities are set in the admin form and the grid, over REST (`sort_order`) and in the import file
(`sort_order`, empty meaning 0 for a manual row and 10 for an automatic one;
[import-export.md](import-export.md)).

### A hand-written 303

Nothing offers 303 (See Other): the admin, REST and import refuse it. But a rule whose row an admin
has changed to `redirect_type` 303 in the database, **a manual rule**, answers **303 with the
store view's home page**, whatever its target (the target is not read, so a missing page does not
skip it). The request's query string is carried over as for any redirect. The rule's Redirect Type
select in the admin opens empty, and saving needs a type chosen again.

After a database edit of a **wildcard** rule's `redirect_type` or `sort_order`, clean the
"Redirect Rules" cache (System > Cache Management): wildcard patterns are cached, so the old value is
served until then. Exact rules are read live and need nothing.

An **automatic** rule holding 303 is invalid: it is skipped like a rule with any other status code
the module can't answer with, and the log says so.

### Category 0

A rule whose target is category **0**, the installation root, never has a page to send a visitor to,
so it never redirects: a manual rule with it is skipped (the next rule answers), as for any
unavailable category. It is allowed only on a rule for all store views, or one that includes a store
view of a store whose root category is 0 (core's "no root of its own"); a rule limited to store views
whose store has a real root is refused when saved, since it could never apply. Test a URL says which
of the two cases a skipped rule was in.

## Query strings

With *Keep the Query String* on, the request's parameters are added after the target's own; where both
name the same parameter, the **target's value wins**:

| Target | Request | Redirects to |
|---|---|---|
| `new` | `/old?utm_source=mail` | `new?utm_source=mail` |
| `new?ref=rule` | `/old?ref=mail&x=1` | `new?ref=rule&x=1` |
| `new#top` | `/old?x=1` | `new?x=1#top` |

This applies to query-specific rules too: `product?id=42` → `p/42` sends `/product?id=42` to
`p/42?id=42`. Give the target its own parameter to override one.

Parameters are carried over as written (`a[]=1&a[]=2` stays so), with any character that has no
business in a URL — a space, a quote, `<`, a line break — percent-encoded. With the setting off,
only the target's own query string is sent.

## Targets

| Target type | Becomes |
|---|---|
| Path, such as `new-page.html` or `/` (the home page) | That path on the store view's base URL |
| Absolute URL, such as `https://partner.example/page` | That URL; captures can't change its host |
| Product, category, CMS page | The page's own URL in the store view the request is for |

A product resolves only while it is enabled, visible in the catalog or search, and has a URL in the
store view; a category only while it is active **and inside the store view's root category tree**
(the root itself never has a page; a store group whose root category is 0, which core means as "the
whole category tree", counts every category as inside): the rule core's own category page applies, so a category
outside the tree is "unavailable" here exactly as its URL is a 404 on the storefront, even if a
URL rewrite for it exists in the store view; a CMS page only while it is enabled and assigned to
the store view or to all store views. A product's own URL is used, never a category-path URL.

When a target can't be resolved, the rule doesn't match and the next rule answers (step 6). The log
says which rule and why, at most once an hour per rule:

```
Redirect rule 12 skipped in store view 1: its target product 42 is missing, switched off, or has no
URL in that store view. The next matching rule answers instead.
```

A 410 rule needs no target: it answers with Magento's not-found page and status 410.

## Safety

The open-redirect guard runs on every location before it is sent:

- **A path** (no scheme) is always put on the store view's own base URL, after removing any leading
  `/` and `\`. `//evil.example`, `/\evil.example` and `%2F%2Fevil.example` all stay on your host.
- **An absolute URL** must be `http` or `https`, have a host, have no user name or password, and
  keep the host and port written in the rule's target.
- **A control character** anywhere (a line break, a tab, NUL) is refused, so a location can never
  add a header to the response.

The same checks are made when a rule is saved (a user name or a backslash in an absolute target's
host, or white space around a target, is refused there, where you see why). The automatic product
redirect's location passes the guard too.

Anything else — `javascript:`, `data:`, `mailto:`, a host changed by a capture — is refused, the
rule doesn't match, and the refusal is logged. Note that a target whose first segment holds a `:`,
such as `sale:summer`, reads as a URL scheme and is refused; write `./sale:summer`.

## Very long requests

A request whose path plus query string is longer than **8,192 bytes** matches no rule, in either
stage, and the automatic product redirect isn't asked either. The length is the raw, undecoded
length of the path without its leading `/` (the storefront, Test a URL and GraphQL's `route` all
measure it so), plus `?` and the query string when there is one. A request of exactly 8,192 bytes is still matched; 8,193 is not. No real
rule is anywhere near that long, and the cap keeps one request from making the module normalise
and pattern-match arbitrary amounts of text. The request is logged as a warning (the length, never
the URL), at most once an hour. Test a URL and `redirect:test` report it the same way.

## Testing a URL

The admin's **Test a URL** page and the `redirect:test` command show the matcher's own decision for
a URL in a store view, without counting a hit:

```bash
bin/magento redirect:test https://shop.example/old-page --store=default
bin/magento redirect:test '/old-page?utm_source=mail' --store=default
```

For each stage they show the rule that answers, its captures and the final location — or why
nothing matched: redirects switched off, no active rules for the stage, a rule skipped because its
target page can't be reached, a location the guard refused, or a rule whose case differs while
matching is case-sensitive. Both stages are shown, because only the storefront knows whether
Magento has a page at the URL: the always-apply answer applies regardless; the not-found answer
only when the page doesn't exist.

Developers can get the same record from `MageOS\Redirect\Model\Explain::explain($url, $storeId)`,
or for one stage from `MageOS\Redirect\Model\Matcher::decide()`. Both are internal and may change
in a minor release; `RedirectMatcherInterface` is the contract.

## What it costs

The rule cache ("Redirect Rules" in Cache Management) holds, per store view and stage, whether any
exact rule exists and every pattern, compiled. Any rule change cleans it. The figures below hold
only with the Redirect Rules cache type **enabled**, and warm:

| Request | Database queries |
|---|---|
| Redirects switched off for the store view | 0 |
| No active rule for the stage in the store view | 0 |
| An exact rule matches, or nothing matches | 1 |
| A pattern matches | 1 (the exact lookup; 0 if the store view has only patterns) |
| …with a product, category or CMS page target | 1 more |

The first request after a change rebuilds the store view's entry (2 queries). **Keep the Redirect
Rules cache enabled**: disabled, every storefront request rebuilds it. The matcher also remembers
each answer for the rest of the request, so a router asked twice costs nothing more; a long-lived
worker resets that between requests (`ResetAfterRequestInterface`).

The sitemap check used by the MageOS_Seo integration (`MageOS\Redirect\Model\PathChecker`) applies
the same steps 1 to 5 to a whole batch of URLs at once — always-apply rules only, no query string,
targets not resolved — in one query per batch, and 0 when the store view has no always-apply rules.
It keeps nothing between calls, because it runs inside a long-lived queue consumer. It is internal
and may change in a minor release.

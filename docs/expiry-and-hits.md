# Rule expiry and hit counters

This page explains two things a redirect rule can carry besides its path and target: an **expiry
date**, after which the rule switches itself off, and a **hit count**, which tells you how often the
rule was served and when it last was. It is written for merchants who maintain rules and for
developers who read the counts or extend the module.

---

## Expiry

A rule may have an **Expires** date and time, in UTC. It is set in the admin form's Expires field, in
the REST field `expires_at` (`Y-m-d H:i:s`, UTC) or in the `expires_at` column of a CSV import. A
rule without one never expires. Typical use: a campaign URL that should redirect until the campaign
ends.

### When a rule stops serving

Expiry is done by a **cron job that runs hourly**, at minute 17 of every hour
(`mageos_redirect_expire_rules`, group `default`, schedule `17 * * * *`). It finds the active rules
whose date has passed and deactivates them. This means a rule can keep serving for **up to an hour
after its date** (a little over, counting the minutes to the next minute 17). That is by design: matching never reads the clock, so
the compiled rule cache never depends on the time of day and can never go stale just because time
passed. The only thing that changes a rule's behaviour is a change to the rule, and the expiry job
makes exactly that change.

If the hour matters to you, set the date an hour earlier. If cron is not running, rules do not
expire at all: check `cron_schedule` for the job `mageos_redirect_expire_rules`.

### What the job does

- It works in batches of 500 rules, with one `UPDATE` per batch, and sets `updated_at`.
- Rules are **deactivated, not deleted**. The rule keeps its path, target, store views, hit counts
  and its *Expires at* date, so nothing is lost and the change is reversible.
- The whole run ends in **one** `mageos_redirect_rules_changed` event, however many rules expired:
  the rule cache is cleaned once and one sitemap rebuild is requested, not one per rule. It purges
  **no pages**: deactivating a rule never makes a cached page wrong (a page that was redirected
  simply isn't cached, and one that wasn't is unaffected). A run with nothing due writes nothing and
  dispatches nothing.
- It logs one line (`MageOS_Redirect: expiry run deactivated N redirect rules.`) at `info` level.
- If a batch fails, the exception reaches cron (the job shows as an error) and the batches that did
  commit are still reported through the event.

### Finding expired rules

The rules grid has an **Expired** filter. **Expired** means *inactive with a date in the past*: it is
what the expiry job leaves behind, but a rule that someone switched off by hand before its date
shows there too once the date has passed. From there you can delete the rules or give them a new
date.

### Past dates are refused, everywhere

The validator refuses **every** date that is not in the future, on every route in, including on a
rule that has already expired. Three consequences:

- **Admin:** an expired rule can only be edited with a **new date or no date**. Just turning it
  back on does not work.
- **REST:** an expired rule cannot be read and sent back unchanged: its `expires_at` is in the past,
  so the save is refused. Send a new date, or `null` to clear it.
- **Export and import:** an exported expired rule is not re-imported as it is. Change or clear its
  `expires_at` in the CSV first.

The one exception is **switching an active rule off**: a save whose only change is `is_active` from
on to off skips the date check, because disabling a rule isn't renewing it. This is how an expired
rule that is still active (its hour hasn't come round yet) can be switched off by hand, in the admin
or over REST. Change anything else in the same save and the date is checked again.

### Automatic rules

Rules the module creates itself for removed products take their expiry from the *Keep Automatic
Redirects For (Days)* setting when it is set (see `docs/automatic-redirects.md`).

---

## Hit counters

Every time a rule serves a response, whether a redirect or a 410, the module counts it. The count
and the time of the last hit are kept in their own table, `mageos_redirect_hit`, not on the rule. So
serving a rule never changes the rule: its `updated_at` stays put and no cache is cleaned.

### What the numbers mean

- **Per store view, in the table.** One row per rule and store view that served it: `hits` and
  `last_hit_at` (UTC). A rule for all store views that is served on two storefronts has two rows.
- **Summed, everywhere else.** The REST field `hits`, the grid column and the PHP interface
  (`RedirectInterface::getHits()`) are the sum over all store views, and `last_hit_at` is the latest
  of them. A rule never served has `hits` 0 and `last_hit_at` null. Both are read-only: values sent
  on save are ignored.
- **What is counted:** one response served from a rule. Asking is not serving: `redirect:test`, the
  admin's Test a URL, the sitemap's redirected-URL check and the automatic redirect for disabled
  products (which serves no rule) count nothing. The storefront and the GraphQL `route` query count
  through `MageOS\Redirect\Api\HitRecorderInterface::record()`, which counts a rule once per
  request and store view: a GraphQL request that asks `route` for one URL under several aliases is
  one response.

### The `count_hits` switch and what counting costs

*Stores > Configuration > MageOS SEO > Redirects > General > Count Hits*
(`mageos_redirect/general/count_hits`, default on, per store view). Off, nothing is counted for that
store view and no query runs.

On, a served rule costs **one write**: a single
`INSERT … ON DUPLICATE KEY UPDATE hits = hits + 1, last_hit_at = <UTC now>` on a narrow table, with
no read first. Two things follow:

- Counts are exact: concurrent hits never overwrite each other.
- Concurrent hits on **one rule** queue on that row's lock, each for the length of one small write.
  A single rule that takes a very high rate of hits (a popular old URL, say) is where this shows up
  first. If it does, switch counting off for that store view.

A failed write never breaks the redirect. It is logged at `critical` with the rule and store view
IDs, and the visitor still gets the answer. The log line is written **at most once per rule per
hour**, so a database fault can't flood the log through a redirect URL, yet is never silent: a
counter that silently stopped would look like a rule nobody visits.

### Finding dead rules

Sort or filter the grid by **Hits** and **Last Hit**:

- `hits` 0: never served since counting began (or since counting was last switched on).
- `last_hit_at` long ago: served once, but not lately.

Both are candidates for deletion. Check that counting was on for long enough first: a rule created
last week with 0 hits proves little, and a store view with `count_hits` off shows 0 for everything.
Seasonal URLs (a Christmas page) look dead for most of the year.

---

## For developers

| Class | Role |
|---|---|
| `Model\Hit\Recorder` | Implements `HitRecorderInterface`. Checks the switch, makes the write, catches any failure and logs it at `critical` through `Log\Throttle` (once per rule per hour). Callers do neither. |
| `Model\ResourceModel\Hit` | The upsert. Writes only. |
| `Cron\ExpireRules` | The hourly job. Runs the deactivator and logs the count. |
| `Model\Expiry\Deactivator` | The batches and the event. Uses `Cache\ChangeBuffer`, so one event carries every entry (`before` active, `after` the same state inactive). |
| `Model\ResourceModel\Expiry` | The read of due rules and the one-`UPDATE` deactivation. |

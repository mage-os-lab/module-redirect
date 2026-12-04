# Managing redirects in the admin

Everything here is under **Marketing → SEO → Redirects**. The settings are under **Stores →
Configuration → MageOS SEO → Redirects**. This page covers the grid, the form, Test a URL, the
`redirect:test` command, the settings and the permissions. How a request path is matched is in
[matching.md](matching.md).

The admin says "store" where core says "store view": a rule's **Store** is a store view. Core's own
option, "All Store Views", keeps its name.

**Test with a temporary redirect first.** Browsers and search engines keep a 301 or 308 for a long
time, and deleting or changing the rule does not recall it from the browsers that already followed
it. Try a new rule as a 302 or 307, check it with Test a URL, and change it to 301 once you are sure.

## The grid

One row per rule. Columns:

| Column | Shows |
|---|---|
| ID | The rule's number. |
| Request Path | The address that is redirected, without the store's web address and without a leading slash. It may hold `*`. |
| Target | The URL or path the rule sends visitors to; for a product, category or CMS page, the kind and its ID; `(none: 410 Gone)` for a rule that shows the gone page. |
| Type | The status code: 301, 302, 307, 308 or 410. |
| Priority | When two rules are equally specific, the lower number wins ([matching.md](matching.md#priority)). Manual rules have 0 unless set; automatic rules 10. |
| Stage | **Always**: the rule applies first, even where Magento has a page at that address. **Only when not found**: it applies only where Magento would answer "page not found". |
| Active | Whether the rule is switched on. |
| Expired | **Yes** for a rule that is off *and* whose expiry date has passed, which is what the hourly expiry job leaves behind. |
| Store | "All Store Views", or the names of the stores the rule covers. |
| Source | **Manual** (added in the admin, over REST or by import) or **Automatic** (created by the module for a removed product, see [automatic-redirects.md](automatic-redirects.md)). |
| Expires | When the rule is switched off. |
| Hits | How often the rule has been served, across stores. |
| Last Hit | When it was last served. |
| Updated | When the rule last changed. |

The **Add Redirect** button above the grid opens an empty form (it is shown to roles that may save
redirects); **Test a URL** is beside it.

Every column except Target and Store can be sorted; **Hits** and **Last Hit** are there to
find rules nobody uses (sort by Hits ascending, or filter Hits to `0` to `0`). Open **Filters** to
filter on any column. To find the rules the expiry job switched off, set **Expired** to *Yes*.

The **Store** filter matches exact stores: choosing a store shows the rules that list that store, and
hides the rules for "All Store Views", which cover it without listing it. To see those, filter on
"All Store Views".

*Expires*, *Last Hit* and *Updated* are shown in your admin's locale format and time zone (the time
zone is set under **Stores → Configuration → General → Locale Options**). They are stored in UTC.

**Mass actions** act on the rows ticked, or on every row matching the filters when "Select All" is
used: **Enable**, **Disable** and **Delete**. Enable and Disable are offered to roles that may save
redirects, Delete to roles that may delete them. Each rule goes through the same checks as the form,
so a rule that can't be saved (for example one whose expiry date has passed, when you enable it) is
reported by its ID and left alone while the others are changed. Disabling a rule whose expiry has
passed works. A mass action counts as one change however many rules it touches, so the cache clean,
page purge and sitemap rebuild each happen once.

Per row: **Edit** and **Delete** (Delete asks for confirmation).

## The form

| Field | Notes |
|---|---|
| Request Path | Required. Without the store's web address and without a leading slash: `old-page.html`. `*` matches any text, slashes included; each `*` is a capture the target can use as `$1`, `$2`…. `old-category/*` matches everything below `old-category/`. `?name=value` makes the rule match only requests with that query string. |
| Redirect To | What the rule points at: **URL or path**, **Product**, **Category** or **CMS page**. Only the matching field below is shown. |
| Target URL or Path | For a URL rule. A path on the store (`new-page.html`), `/` for the home page, or a full address (`https://www.example.com/new-page`). May use `$1`…. |
| Product ID | For a product rule: the ID column of Catalog → Products. |
| Category | For a category rule: choose from the category tree. |
| CMS Page | For a CMS page rule: choose from the list. |
| Redirect Type | 301 and 308 are permanent, 302 and 307 temporary. **410 Gone** answers with status 410 and needs no target; visitors see the store's configured "no-route" CMS page (Stores → Configuration → General → Web → Default Pages → CMS No Route Page), or core's default not-found text if that page is missing or disabled. |
| Only When Not Found | Off: the rule applies first. On: it applies only where Magento has no page, so it can never hide a live page. |
| Active | Switch a rule off without deleting it. |
| Store | Required. "All Store Views" covers every one. |
| Priority | Required, a whole number from 0 up, 0 for a new rule. Lower numbers win when two rules are equally specific: a rule's request path and store decide first, the priority only breaks a tie ([matching.md](matching.md#priority)). |
| Expires | Optional. When the rule is switched off, in the time zone set under Stores → Configuration → General → Locale Options (the field's note says so); it is stored in UTC. The expiry job runs hourly, so a rule can serve up to an hour past its date. |
| Comment | A note for other admins. Never shown to visitors. |
| Hits, Last Hit | Read-only. Last Hit is shown in the same time zone. |

**A rule whose type was written into the database as 303.** The form offers no 303, and a save
refuses it. If you open such a rule (a manual rule an admin changed by hand; it sends visitors to the
home page, [matching.md](matching.md#a-hand-written-303)), **Redirect Type** shows an empty "Choose a
type" entry, and saving without choosing one is refused with a message naming the types on offer.
Choose one to replace the 303, or leave the rule as it is.

**A stored value the form cannot show.** An invalid value is never shown as a valid one. "Redirect To" and
"Redirect Type" open with an empty "Choose ..." entry when the stored value isn't one they offer, are
required, and a save without a choice is refused. "Active" and "Only When Not Found" are toggles, which
can only show on or off: if a rule's stored value is neither 0 nor 1 (a hand edit), the form says which
field holds what and shows a required box, "I have set Active and Only When Not Found as intended". Save
refuses the rule until the box is ticked, and then writes the toggles as they are set. The box does not
appear for a new rule or for valid values.

**Saving** runs the module's one validation, the same one REST and import use. If anything is wrong,
*every* problem is listed, each naming the field as the form labels it, and the form keeps what you
typed. The checks include: a request path (not empty, at most 5 `*`), a target that is not the request
path itself, no `$n` beyond the number of `*`, a target that is a path or an `http`/`https` address with
a plain host (no `javascript:` or other scheme, no user name, password or backslash in the host, no
capture in the scheme or host), at least one store, and **no two rules with the same request path,
store and source**. Save does not try to refuse every `//host` form: when a rule fires, the storefront
keeps any target that begins with `//` on the store's own host, so a path can't send visitors to
another site.

**An expired rule.** A rule whose *Expires* date has passed is switched off by the expiry job. It can't be
saved again with that date: set a new date in the future, or clear the field, and then switch it on.
The same applies to enabling it from the grid. **Switching an expired rule off works:** saving it with
Active turned off, or using Disable in the grid, is allowed while the date is still in the past, because
disabling isn't renewing.

**Save** returns to the grid; **Save & Continue Edit** stays on the form. **Delete** (on an existing
rule) asks for confirmation.

## Test a URL

**Marketing → SEO → Redirects → Test a URL** (the button above the grid). Enter an address or path
(`/old-page.html`, or `https://shop.example/old-page.html`) and choose a store, then **Test**. It shows,
in plain words:

- what was looked up (the path and query, in that store);
- for **always-apply rules** and for **not-found-only rules** separately: whether a rule applies and
  which (a link opens it), the status code and the final location a visitor is sent to, or why nothing
  matched;
- every rule that was looked at and what happened to it: used, or skipped and why (for example, its
  product is disabled in that store);
- the result for a visitor: always-apply rules win; a not-found-only rule applies only if Magento
  has no page at that address.

It asks the same matcher the storefront does. **It counts no hits and changes nothing.** Anyone who can
view redirects can use it.

## `redirect:test`

```
bin/magento redirect:test <url> [--store=<store code> | -s <store code>]
```

Prints the same explanation in the terminal. `<url>` is a full address or a path (quote it if it has `?`
or `&`). `--store` and `-s` do the same. Without them the default store is used.

| Exit code | Meaning |
|---|---|
| 0 | A rule applies. |
| 1 | No rule applies. |
| 2 | The input was refused: an empty URL or an unknown store code. |

Like Test a URL, it counts nothing.

## Settings

**Stores → Configuration → MageOS SEO → Redirects**, settable per store view.

Every select here is required and starts with an empty "-- Please Select --" entry. A stored value the
select doesn't offer (a hand edit of the database or a config file) shows as that empty entry, never as
a valid option, and saving it empty is refused with a message. Where a store view or website uses the
default ("Use Default" ticked), nothing is saved and the inherited value shows.

**General**

| Setting | Default | |
|---|---|---|
| Enable Redirects | Yes | No: no rule is checked and no redirect is served in the store. Rules are kept. |
| Match Case | No | Yes: `Old-Page` no longer matches a rule for `old-page`. |
| Keep the Query String | Yes | Yes: the requested URL's parameters are added to the address the visitor is sent to; the target's own value wins when both have the parameter. |
| Count Hits | Yes | Each served rule costs one small database write. Turn off for a store with very heavy redirect traffic. |

**Automatic Redirects** (both off until you turn them on; see [automatic-redirects.md](automatic-redirects.md))

| Setting | Default | |
|---|---|---|
| Redirect Disabled Products | No | A disabled product's address goes to one of its categories. |
| Redirect Removed Products | No | A deleted, hidden or website-removed product's addresses are saved as redirect rules. |
| Redirect Type | 301 | 301, 302, 307 or 308. |
| If the Category Is Not Available | Home page | Home page, "410 Gone" page, standard "404 Not Found" page, or a custom URL. Google may treat many redirects to the home page as soft 404 errors. |
| Custom URL | empty | For "Custom URL". Empty gives the standard 404 page. |
| Keep Automatic Redirects For (Days) | empty | Digits only. Empty keeps them for ever. Google advises keeping redirects for at least a year (365). |

## Permissions

Under **System → Permissions → User Roles → Role Resources**:

| Resource | Allows |
|---|---|
| Marketing → SEO → Redirects (`MageOS_Redirect::redirect`) | See the grid and forms, and use Test a URL. |
| … → Save Redirects (`MageOS_Redirect::redirect_save`) | Add and change rules, including Enable and Disable. |
| … → Delete Redirects (`MageOS_Redirect::redirect_delete`) | Delete rules, one at a time or in bulk. |
| Stores → Settings → Configuration → Redirects Configuration (`MageOS_Redirect::config`) | The settings above. |

Buttons and mass actions an admin has no permission for are not shown, and the actions refuse them
regardless. The same three grants guard the REST API ([rest-api.md](rest-api.md)). Import also needs
them (Save Redirects, and Delete Redirects for Replace and Delete) on top of core's Import permission;
see [import-export.md](import-export.md).

## For developers

- The admin adds **no validation of its own**: `Controller\Adminhtml\Redirect\Save` converts posted text
  to the Data interface's types and calls `RedirectRepositoryInterface::save()`, which runs
  `Model\Redirect\Validator`. A value it can't convert (a store that isn't a number) is passed on
  as something the Validator refuses, never as a default.
- The Validator names fields by their code (`"request_path"`), which REST needs. `Ui\Message\ErrorList`
  rewrites the codes to the form's labels for the admin's messages; add a label there when a field
  is added.
- The grid's mass actions are `Ui\Component\Listing\MassAction\GatedAction`, which drops an action
  from the menu when the admin lacks its `aclResource` (core's mass actions have no such setting).
- Mass actions wrap their work in `Model\Cache\ChangeBuffer::collect()`; do not wrap them in a
  transaction of your own.
- The grid's data source is `Ui\DataProvider\Redirect\ListingCollection`, which extends the module's
  own collection (store views, hits, last hit) and adds the `expired` field; register another listing on
  it the same way, in the **global** `etc/di.xml`. Core declares `CollectionFactory`'s `collections`
  there, and the same item in `etc/adminhtml/di.xml` would replace the whole list in the admin, so
  every other admin grid would lose its collection.
- Posted form fields: `redirect_id`, `request_path`, `target_type`, `target_path`,
  `target_product_id`, `target_category_id`, `target_cms_page_id` (or `target_entity_id`),
  `redirect_type`, `not_found_only`, `is_active`, `store_ids[]`, `sort_order`, `expires_at`, `comment`.
  `hits` and `last_hit_at` are ignored; `source` is never read (kept on update, `manual` on create).
- `redirect:test` and Test a URL share `Ui\TestUrl\Inspector` (checks the input, asks `Model\Explain`)
  and `Ui\TestUrl\Narrator` (the wording). Change the wording in one place.

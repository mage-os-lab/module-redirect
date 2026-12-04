# Importing and exporting redirect rules

Redirect rules move in and out as CSV files through Magento's own **System > Data Transfer**
pages. The entity is called **Redirect Rules** (code `mageos_redirect`), for both import and
export, and the file format is the same both ways: whatever an export writes, an import reads.

There is no importer for any other redirect tool. To bring rules in from another system, put them
into this format (a spreadsheet is enough) and import the file; the worked example below shows how.

## The columns

One rule per row, with a header row. Column names are lower case, exactly as below, in any order.
`request_path`, `target` and `store_view_code` must be present as columns; the others may be left
out of the file, or left empty in a row, and then take the default. **A column this table doesn't list
refuses the file**, so a spreadsheet's spare columns (the `note` or `notes` column of the worked example,
say) must be removed before the file is imported. The **Delete** behaviour is the exception: it needs
only `request_path` and `store_view_code`, and ignores every other column, as
[its section](#the-behaviours) says.

| Column | What it holds | If empty |
|---|---|---|
| `request_path` | The URL to redirect, relative to the store view's base URL: `old-page.html`. A leading or trailing `/` is ignored. May hold `*` wildcards (up to five) and one `?query`. | Refused |
| `target` | Where to send visitors: a path (`new-page.html`), a full `http://` or `https://` URL, or a reference (see below). For a wildcard rule it may use `$1`, `$2`... for what each `*` matched. | Refused, except for a 410 row |
| `redirect_type` | `301`, `302`, `307`, `308`, or `410` (gone: the not-found page with status 410, no target needed). | `301` |
| `store_view_code` | `all` for every store, or store codes separated by commas: `default,german`. (The column keeps core's name for a store's code.) | Refused |
| `not_found_only` | `1` if the rule applies only when Magento would answer 404, `0` if it applies before Magento's own URLs. Also read: `yes`, `no`, `true`, `false`. | `0` |
| `is_active` | `1` or `0` (same alternatives). | `1` |
| `expires_at` | When the rule switches itself off, in UTC, as `YYYY-MM-DD HH:MM:SS`. | Never expires |
| `comment` | A note for whoever reads the rule later. | No comment |
| `source` | `manual` or `auto`. Rules the module creates for removed products are `auto`. | `manual` |
| `sort_order` | The rule's **Priority**: a whole number, 0 or more. When two rules are equally specific the lower number wins ([matching.md](matching.md#priority)). | `0` for a `manual` row, `10` for an `auto` row |

The `sort_order` column is last, and may be missing from a file written before it existed: every row
then takes its default. Because an empty cell means the default, **importing a row with an empty
`sort_order` over a stored rule sets that rule's priority back to the default**, as for every other
column. A cell that isn't a whole number (`-1`, `high`, `1.5`) refuses the file.

An export writes `not_found_only` and `is_active` as `1` and `0`, `store_view_code` as `all` or
codes in store ID order, and an empty `expires_at` for a rule that never expires.

### References in `target`

Product, category and CMS page IDs differ between installations, so the file names them by something
that doesn't:

- `product:<sku>` - for example `product:24-MB01`
- `category:<name path>` or `category:<id>` - a category, by its name path or its ID (see below)
- `cms_page:<identifier>` - the page's URL key, for example `cms_page:about-us`

#### Categories: name path or ID

A category can be written in two forms, and an import reads both:

| Cell | Means |
|---|---|
| `category:Default Category/Men/Shirts` | The category with that **name path** |
| `category:12` | The category with ID 12 |
| `category:0` | Category 0, the installation root (see [matching.md](matching.md#category-0)) |

The name path is the form Magento's product import uses for categories, so a path copied from a
product file works: the category names from below the tree root, **starting with the store's root
category's name**, separated by `/`. A `/` inside a name is written `\/`
(`category:Default Category/Pants\/Shorts` is the category *Pants/Shorts* under *Default Category*).
Letter case is ignored, and the names are the ones shown at **All Store Views** (the admin's names,
not a store view's own). Text after `category:` that is only digits is always an ID, never a name.

Unlike the product import, **this import never creates categories**:

- a path no category has refuses the row, and the report shows the row's number and the path;
- a path that **more than one** category has (two categories of the same name under the same
  parent) refuses the row and lists the category IDs that match. Use the ID of the one you mean;
- an ID that no category has refuses the row.

An export writes category targets as name paths by default; see [Exporting](#exporting).

A reference is looked up when the file is checked. One that doesn't resolve (no such SKU, category or
active page) refuses the file. A CMS page identifier can be a different page in different stores;
if the row's stores reach more than one page, the row is refused as ambiguous - give each store its
own row.

## Importing

Open **System > Data Transfer > Import**, choose entity **Redirect Rules**, choose a behaviour, upload
the file and press **Check Data**. Only when the check passes does an **Import** button appear.

**Permissions.** Core's **Import** permission is not enough. In an admin session the role also needs
**Save Redirects** (Marketing > SEO > Redirects), and **Delete Redirects** as well for the **Replace**
and **Delete** behaviours, which delete rules. A role without them is refused with a message naming the
missing permission, and nothing is checked, staged or written. Outside an admin session (an import
started from the command line or a queue consumer) there is no admin role, so nothing is checked: the
person running those already has the server.

**Size.** Core reads the whole file and the module plans it whole, so a large file is held in memory
at once. Split a very large file (many tens of thousands of rows) into several; with Add/Update each
part can be imported on its own.

### The file is checked whole, and written whole

Every row is checked before anything is written, and if any row has a problem **the whole file is
refused**, however many rows are good. This is deliberate: rules are a set (one rule per request
path, source and store), and a half-applied set is harder to repair than a file you fix and run
again. It holds whatever "Validation Strategy" or "Allowed Errors Count" you pick on the form: they
cannot let a partial file through.

The report lists each problem with its row number. **Row 1 is the first row under the header** (row 2
in a spreadsheet). Every problem of every row is listed, not only the first.

What counts as a problem:

- any rule limit (too long, too many `*`, a `$3` with only two `*`, a target that loops back to the
  request path, an unsafe URL scheme, a redirect type that isn't one of the five, and so on - these
  are the same checks as saving a rule in the admin or over REST). A hand-written 303 is exported as
  303, and an import refuses that row, because 303 isn't one of the redirect types a file may set;
- a `store_view_code` that isn't `all` or the code of a store. Codes are shown under
  **Stores > All Stores**; an unknown code is refused, never skipped;
- a reference in `target` that doesn't resolve;
- **an `expires_at` that has already passed.** A rule whose date is in the past would be switched off
  within the hour, so it is refused like any invalid row. Blank the date or set a later one. (An
  export includes the date of rules that have already expired and switched off; clear those dates in
  the file before importing it again.)
- two rows of the file for the same request path, source and store (paths are compared without
  regard to case, as the database does);
- a row that clashes with a stored rule, as each behaviour below describes.

### The behaviours

A rule is identified by its **request path** (as stored: slashes trimmed, parameters sorted),
its **source** and its **exact set of stores**. A row "matches" a stored rule when all three
are the same. The quoted names below (Add/Update, Replace, Delete) are the form's own.

**Add/Update** (code `append`)
- A row that matches a stored rule updates it. Every column of the row is applied, so an empty cell
  resets that field to its default. The rule keeps its ID, its hit counts and its creation time. A
  row that would change nothing is not written at all.
- A row that matches no rule creates one.
- A row that shares a request path and source with a stored rule whose stores are *different* (the
  rule covers `default,german`, the row only `default`) is refused: the message names the rule and its
  stores. Make the row list exactly the rule's stores, delete the rule first, or use Replace.
- Rules the file doesn't mention are left alone.

**Replace** (code `replace`)
- Does everything Add/Update does, and then deletes every stored rule that no row of the file
  matches - **but only among the sources that appear in the file.** A file of manual rules leaves
  automatic rules alone; a file that holds both removes the unlisted ones of both.
- A stored rule that overlaps a row without matching it (the stores differ) is not a conflict
  here: it is deleted and the row creates its replacement.
- An empty file replaces nothing. Replace with a file you built from an export only gives the same
  rules back if the export wasn't filtered by anything but source; with other filters, the rules the
  filter left out are deleted.
- Export, then Replace, gives back the same rule set: this is the round trip. Rules keep their IDs
  and hit counts. The one exception is a rule whose type was hand-written as 303 in the database: its
  row is refused, so the whole file is. Change the row to one of the five types, or remove it; with
  Replace, a removed row deletes that rule.

**Delete** (code `delete`)
- Only `request_path`, `store_view_code` and (optionally) `source` are read; the other columns may be
  left out and are ignored.
- A row deletes the rule it matches. A row that matches no rule - including one whose stores
  only partly overlap a rule's, in which case the message says which stores to list - refuses
  the file.

### One change event

The whole import counts as one change: the rule cache is cleaned once, cached pages that a new rule
now redirects are purged once, and the sitemap is rebuilt once, however many rules the file touches.

If a write fails half way (rules changed between the check and the import, say) the message says how
many rules were created, updated and deleted before it stopped. Those changes stay; fix the cause and
import the file again, which resumes cleanly because rows that are already applied change nothing.

## Exporting

**System > Data Transfer > Export**, entity **Redirect Rules**. The filters on the form:

| Filter | Keeps |
|---|---|
| Request Path (contains) | rules whose path contains the text |
| Redirect Type | one status code |
| Store | rules for that store; "All Store Views" is the rules marked `all` |
| Only When Not Found | yes or no |
| Active | yes or no |
| Expires | a from/to range of dates, compared as UTC like the file's `expires_at` |
| Source | manual or automatic |
| Hits | a from/to range of times served; `0` to `0` finds the rules nobody reaches |
| Category targets as | **Name path** or **ID**. Not a filter: it keeps every rule and only changes how a category target is written. Left unselected it is Name path |

The form's "Exclude" checkboxes are ignored: a file with columns missing would not import.

**Category targets.** With *Name path* a category target is written as `category:Default Category/Men`
(the form the import reads, `\/` for a `/` inside a name), with *ID* as `category:12`. Two kinds of
category are written as `category:<id>` in both: category 0 and any category that has no name path
(the tree root). So is a category whose name path another category shares, and one whose whole path is
digits or that starts or ends with a space, because an import could not take those back by name. Product and CMS page targets are not
affected. Name paths are portable between installations where IDs are not, which is why they are the
default; choose ID for a file you will import into the same installation.

- **A shared name path warns.** In Name path mode, when any rule's category is written as an ID because
  another category has the same name path, the export adds one **Major** notification to the admin,
  next to core's "Your export file is ready": *Some category targets were exported as IDs*. It gives the
  number of redirects and the category IDs (the first 20, then "…"), says the file imports back
  correctly into this store, and that giving those categories unique names exports them as name paths.
  Nothing is raised in ID mode, or when no path was shared.
- **A path of only digits does not warn.** A store root category whose own name is only digits (a
  root named `2024`, say) would read as an ID on import, so it is always written as `category:<id>`,
  silently.
- **A path with a leading or trailing space does not warn.** The import trims the whole cell, as core
  does, so a path that starts or ends with a space (a category name with a stray space at either end)
  could not be read back by name. It is always written as `category:<id>`, silently, and is not counted
  in the notification.

**Exporting programmatically.** The choice is the filter `category_targets` in the export's
`export_filter` array: `path` (Name path) or `id` (ID). Left out, or empty, it is `path`. Any other
value is also read as `path`. It narrows no rule. For example, in the data given to core's export model:

```php
['entity' => 'mageos_redirect', 'file_format' => 'csv',
 'export_filter' => ['category_targets' => 'id']]
```

**Permissions.** Export stays under core's **Export** permission, which this module doesn't narrow:
a role that may export can export *every* rule of this entity, whatever its Redirects permissions.
Grant Export only to roles you would trust to read all the rules (they include comments).

Cells that start with `=`, `+`, `-`, `@`, a tab or a carriage return would run as formulas when the
file is opened in a spreadsheet. They are written with one space in front. (Magento's CSV writer adds
the space for `=`, `+` and `-`; this module adds it for the other three, so no cell gets two.) The
import takes that one space off a comment again, so a comment such as `- moved in 2024` survives the
round trip unchanged.

A product, category or page that no longer exists is written as `product:#12` (the ID after a `#`).
Importing that file refuses the row by name, which is better than hiding a broken rule.

## Worked example: moving rules in from another system

You have a spreadsheet of old URLs and new URLs from a previous shop:

| old | new | note |
|---|---|---|
| /shop/old-chair.html | /chairs/oak-chair.html | |
| /shop/old-table.html | product:TBL-100 | |
| /blog/2019/* | /journal/$1 | blog moved |
| /legacy/* | /404-archive | |

1. Add the header and the columns, and fill the rest:

   ```csv
   request_path,target,redirect_type,store_view_code,not_found_only,is_active,expires_at,comment,source
   shop/old-chair.html,chairs/oak-chair.html,301,all,0,1,,,manual
   shop/old-table.html,product:TBL-100,301,all,0,1,,,manual
   blog/2019/*,journal/$1,301,all,0,1,,blog moved,manual
   legacy/*,404-archive,302,all,1,1,<a future date as YYYY-MM-DD HH:MM:SS>,temporary until the archive is rebuilt,manual
   ```

   - The leading `/` may stay; it is ignored.
   - `blog/2019/*` is a wildcard rule: `*` matches any run of characters including `/`, and `$1` in the
     target is whatever it matched, so `blog/2019/spring/post` goes to `journal/spring/post`.
   - The last rule applies only when Magento would answer 404 (`not_found_only` is `1`), so it never
     hides a live page, and it switches itself off on the date given (UTC; use a future date, or a past one is refused).
   - Leave `store_view_code` as `all` or give the store codes the rules are for.
2. In **Import**, choose Redirect Rules and **Add/Update** (use Replace only when this file should
   become the complete set of manual rules). **Check Data**.
3. Fix whatever the report lists, by row number, and check again. Nothing is written until the whole
   file passes.
4. Press **Import**. Test a few of the old URLs.

Keep the original spreadsheet. If you find a mistake after the import, re-import the corrected file
with Add/Update: rows already right change nothing, the wrong ones are updated in place.
